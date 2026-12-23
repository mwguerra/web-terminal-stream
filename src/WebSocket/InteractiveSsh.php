<?php

declare(strict_types=1);

namespace MWGuerra\WebTerminalStream\WebSocket;

use phpseclib3\Common\Functions\Strings;
use phpseclib3\Net\SSH2;

/**
 * SSH2 with live PTY resizing.
 *
 * phpseclib's setWindowSize() only records dimensions used by the pty-req
 * when the shell channel opens — it never informs an already-open shell.
 * Interactive terminals resize constantly, so this subclass adds the
 * RFC 4254 §6.7 "window-change" channel request for the terminal's channel.
 *
 * And one shell per connection: phpseclib's read() and write() open a NEW
 * shell when the channel is closed — of the account that logged in. In a
 * session handed to another account (`runAs`) that put whoever typed after
 * `exit` in a shell of the login account, root included.
 */
class InteractiveSsh extends SSH2
{
    private bool $shellWasOpened = false;

    public function openShell()
    {
        if ($this->shellWasOpened) {
            throw new \RuntimeException('The shell of this session has ended');
        }

        $this->shellWasOpened = true;

        return parent::openShell();
    }

    /**
     * The session IS this command, on a PTY: no login shell exists behind it,
     * so nothing typed early (a Ctrl-C while the profile runs) and no failure
     * of the command can leave the person in one.
     */
    public function openCommand(string $command): void
    {
        $this->shellWasOpened = true;
        $this->enablePTY();

        if ($this->exec($command) !== true) {
            throw new \RuntimeException('The server refused the session command');
        }
    }

    /** Whether the channel the person types into is still open. */
    public function isTerminalOpen(): bool
    {
        return $this->isShellOpen() || $this->isPTYOpen();
    }

    /**
     * Resize the remote PTY of the open terminal.
     */
    public function sendWindowChange(int $columns, int $rows): void
    {
        // Keep the stored size in sync for any future pty-req.
        $this->setWindowSize($columns, $rows);

        $channel = $this->isPTYOpen() ? self::CHANNEL_EXEC : self::CHANNEL_SHELL;

        if (! isset($this->server_channels[$channel])) {
            return;
        }

        $packet = Strings::packSSH2(
            'CNsbN4',
            98, // NET_SSH2_MSG_CHANNEL_REQUEST (runtime-defined constant in phpseclib)
            $this->server_channels[$channel],
            'window-change',
            false, // want_reply
            $columns,
            $rows,
            0, // width in pixels — unknown
            0, // height in pixels — unknown
        );

        $this->send_binary_packet($packet);
    }
}
