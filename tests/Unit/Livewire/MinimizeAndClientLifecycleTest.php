<?php

declare(strict_types=1);

use Livewire\Livewire;
use MWGuerra\WebTerminalStream\Livewire\StreamTerminal;
use MWGuerra\WebTerminalStream\Schemas\Components\WebTerminalStream;

/*
 * Minimise is opt-in: the yellow dot keeps asking the container to close the
 * window unless the application asks for `minimizable()`. The rest pins the
 * browser-side lifecycle rules whose absence lost sessions in 1.3.0.
 */

function terminalHtml(array $props = []): string
{
    return Livewire::test(StreamTerminal::class, [
        'connectionConfig' => ['type' => 'local'],
        'chrome' => 'full',
        ...$props,
    ])->html();
}

describe('minimise', function () {
    it('changes nothing unless asked for', function () {
        $html = terminalHtml();

        expect(substr_count($html, 'class="wts-window-close'))->toBe(2)
            ->and($html)->not->toContain('class="wts-window-minimize')
            ->and($html)->toContain('minimizable: false');
    });

    it('turns the yellow dot into a minimise button when asked', function () {
        $html = terminalHtml(['minimizable' => true]);

        expect(substr_count($html, 'class="wts-window-close'))->toBe(1)
            ->and(substr_count($html, 'class="wts-window-minimize'))->toBe(1)
            ->and($html)->toContain('toggleMinimize()')
            ->and($html)->toContain('minimizable: true')
            ->and($html)->toContain('wts-minimized');
    });

    it('travels from the schema component, with scrollback', function () {
        $props = (fn () => $this->resolveTerminalProperties())->call(
            WebTerminalStream::make()->local()->minimizable()->scrollback(2000)
        );

        expect($props['minimizable'])->toBeTrue()->and($props['scrollback'])->toBe(2000);

        $defaults = (fn () => $this->resolveTerminalProperties())->call(WebTerminalStream::make()->local());

        expect($defaults['minimizable'])->toBeFalse()->and($defaults['scrollback'])->toBeNull();
    });

    it('passes a scrollback limit to the terminal only when one is set', function () {
        expect(terminalHtml())->not->toContain('scrollback:')
            ->and(terminalHtml(['scrollback' => 5000]))->toContain('scrollback: 5000');
    });
});

describe('browser-side lifecycle', function () {
    it('keeps the whole component inside its x-data attribute', function () {
        // The component is written inside a double-quoted attribute: one
        // double quote in a comment or a string ends it there and no terminal
        // on the page works. Parsed the way a browser does.
        foreach ([[], ['minimizable' => true, 'scrollback' => 100], ['connectionBehavior' => 'manual']] as $props) {
            $dom = new DOMDocument;
            @$dom->loadHTML('<?xml encoding="utf-8"?>'.terminalHtml($props));
            $data = (new DOMXPath($dom))->query('//div[contains(@class, "stream-web-terminal")]')->item(0)->getAttribute('x-data');

            expect(trim($data))->toStartWith('{')->toEndWith('}')
                ->and($data)->toContain('toggleMinimize()')
                ->and($data)->toContain('requestClose()')
                ->and($data)->toContain('destroy()')
                ->and(substr_count($data, '{'))->toBe(substr_count($data, '}'));
        }
    });

    it('keeps every socket handler tied to its own socket', function () {
        $html = terminalHtml();

        // A late close of an old socket must not mark the new session closed.
        expect($html)->toContain('if (this.ws !== socket)')
            ->and($html)->toContain('releaseSocket(')
            ->and($html)->not->toContain('this.ws.onclose =');
    });

    it('ignores a second connect while one is on its way', function () {
        expect(terminalHtml())->toContain("this.state === 'connecting' && this._attempt > 0");
    });

    it('builds the terminal before it opens the socket', function () {
        expect(terminalHtml())->toContain('await this.initStream();');
    });

    it('refits and focuses after fullscreen, and cleans up its listeners', function () {
        $html = terminalHtml();

        expect($html)->toContain('this.scheduleFit(true)')
            ->and($html)->toContain("removeEventListener('keydown', this._escapeHandler, true)")
            ->and($html)->toContain('this._visibilityObserver.disconnect()')
            ->and($html)->toContain('this._sizeObserver.disconnect()');
    });

    it('says why the server closed a session', function () {
        $html = terminalHtml(['connectionBehavior' => 'manual']);

        expect($html)->toContain('data-close-notice')
            ->and($html)->toContain(__('web-terminal-stream::terminal.closed.lifetime'));
    });
});
