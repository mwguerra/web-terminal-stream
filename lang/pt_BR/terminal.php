<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Navigation
    |--------------------------------------------------------------------------
    */
    'navigation' => [
        'terminal' => 'Terminal',
        'terminal_logs' => 'Logs do Terminal',
        'tools' => 'Ferramentas',
    ],

    /*
    |--------------------------------------------------------------------------
    | Pages
    |--------------------------------------------------------------------------
    */
    'pages' => [
        'terminal' => [
            'title' => 'Terminal',
            'local_terminal' => 'Terminal Local',
            'local_terminal_description' => 'Execute comandos no sistema local.',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Resource
    |--------------------------------------------------------------------------
    */
    'resource' => [
        'label' => 'Log do Terminal',
        'plural_label' => 'Logs do Terminal',
        'back' => 'Voltar',
    ],

    /*
    |--------------------------------------------------------------------------
    | Table Columns
    |--------------------------------------------------------------------------
    */
    'table' => [
        'time' => 'Horário',
        'event' => 'Evento',
        'terminal' => 'Terminal',
        'type' => 'Tipo',
        'user' => 'Usuário',
        'command' => 'Comando',
        'exit' => 'Saída',
        'host' => 'Servidor',
        'session_id' => 'ID da Sessão',
        'ip_address' => 'Endereço IP',
        'duration' => 'Duração',
        'system' => 'Sistema',
        'localhost' => 'localhost',
    ],

    /*
    |--------------------------------------------------------------------------
    | Table Filters
    |--------------------------------------------------------------------------
    */
    'filters' => [
        'event_type' => 'Tipo de Evento',
        'connection_type' => 'Tipo de Conexão',
        'user' => 'Usuário',
        'terminal' => 'Terminal',
        'failed_commands_only' => 'Apenas Comandos com Falha',
        'from' => 'De',
        'until' => 'Até',
    ],

    /*
    |--------------------------------------------------------------------------
    | Event Types
    |--------------------------------------------------------------------------
    */
    'events' => [
        'connected' => 'Conectado',
        'disconnected' => 'Desconectado',
        'command' => 'Comando',
        'output' => 'Saída',
        'error' => 'Erro',
        'blocked' => 'Bloqueado',
    ],

    /*
    |--------------------------------------------------------------------------
    | Connection Types
    |--------------------------------------------------------------------------
    */
    'connection_types' => [
        'local' => 'Local',
        'ssh' => 'SSH',
    ],

    /*
    |--------------------------------------------------------------------------
    | Infolist (View Page)
    |--------------------------------------------------------------------------
    */
    'infolist' => [
        'event_information' => 'Informações do Evento',
        'event_type' => 'Tipo de Evento',
        'connection_type' => 'Tipo de Conexão',
        'timing' => 'Tempo',
        'timestamp' => 'Data/Hora',
        'execution_time' => 'Tempo de Execução',
        'seconds' => ':count segundos',
        'user_session' => 'Usuário e Sessão',
        'user' => 'Usuário',
        'terminal_identifier' => 'Identificador do Terminal',
        'session_id' => 'ID da Sessão',
        'session_id_copied' => 'ID da sessão copiado',
        'ssh_connection_details' => 'Detalhes da Conexão SSH',
        'host' => 'Servidor',
        'port' => 'Porta',
        'ssh_username' => 'Usuário SSH',
        'command' => 'Comando',
        'command_copied' => 'Comando copiado',
        'exit_code' => 'Código de Saída',
        'output' => 'Saída',
        'client_information' => 'Informações do Cliente',
        'ip_address' => 'Endereço IP',
        'user_agent' => 'User Agent',
        'metadata' => 'Metadados',
        'metadata_key' => 'Chave',
        'metadata_value' => 'Valor',
    ],

    /*
    |--------------------------------------------------------------------------
    | Stream Terminal
    |--------------------------------------------------------------------------
    */
    'stream' => [
        'connect' => 'Conectar',
        'reconnect' => 'Reconectar',
        'connecting' => 'Conectando…',
        'disconnect' => 'Desconectar',
    ],

    /*
    |--------------------------------------------------------------------------
    | Widgets
    |--------------------------------------------------------------------------
    */
    'widgets' => [
        'total_logs' => 'Total de Logs',
        'all_terminal_log_entries' => 'Todos os registros de log do terminal',
        'today' => 'Hoje',
        'logs_created_today' => 'Logs criados hoje',
        'commands' => 'Comandos',
        'total_commands_executed' => 'Total de comandos executados',
        'errors' => 'Erros',
        'total_error_events' => 'Total de eventos de erro',
    ],

    /*
    |--------------------------------------------------------------------------
    | Window controls
    |--------------------------------------------------------------------------
    */
    'window' => [
        'minimize' => 'Minimizar',
        'restore' => 'Restaurar',
        'close' => 'Fechar',
        'fullscreen' => 'Entrar em tela cheia',
        'exit_fullscreen' => 'Sair da tela cheia',
    ],

    'closed' => [
        'start_failed' => 'Não foi possível abrir o terminal no servidor. Verifique se o servidor está acessível e tente de novo.',
        'lifetime' => 'Esta sessão atingiu a duração máxima e foi encerrada.',
        'slow_client' => 'Esta sessão foi encerrada porque o navegador parou de receber a saída.',
        'error' => 'A sessão foi encerrada depois de um erro.',
        'shutdown' => 'O servidor de terminal está reiniciando. Reconecte em instantes.',
        'revoked' => 'Esta sessão foi encerrada porque o seu acesso a este terminal terminou.',
        'refused' => 'Este terminal não pode ser aberto agora.',
        'user_limit' => '{1} Você já tem 1 terminal aberto, que é o limite. Feche-o e tente de novo.|[2,*] Você já tem :count terminais abertos, que é o limite. Feche um e tente de novo.',
    ],

    'metrics' => [
        'fleet' => 'Frota de terminais',
        'no_workers' => 'Sem workers',
        'no_workers_hint' => 'Nenhum processo terminal-stream:serve está publicando. Terminais não conseguem conectar.',
        'live_sessions' => 'Sessões ativas',
        'workers' => 'Workers',
        'workers_healthy' => 'Todos os workers reportando',
        'workers_missing' => ':count worker(s) pararam de reportar',
        'capacity_used' => ':percent% de :capacity de capacidade',
        'capacity_unlimited' => 'Sem teto configurado',
        'connect_p95' => 'Connect SSH p95',
        'connect_hint' => 'Quanto os outros do mesmo worker esperam',
        'sweep_p95' => 'Varredura do loop p95',
        'sweep_hint' => 'Folga do worker; subindo indica saturação',
        'refused' => 'Recusadas',
        'refused_hint' => 'Usuários ficaram sem terminal — adicione workers',
        'refused_none' => 'Ninguém foi recusado',
    ],
];
