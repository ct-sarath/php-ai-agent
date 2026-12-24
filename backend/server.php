<?php
/**
 * Agent server: one long-running PHP process, made asynchronous with
 * OpenSwoole coroutines. The browser connects with a WebSocket to /api/chat;
 * each connection gets its own coroutine and AgentSession.
 *
 * OpenSwoole's runtime hooks make the plain PHP socket and curl calls used in
 * src/ coroutine-aware: while one session waits on OpenAI or an MCP tool,
 * the others keep running. Start it with:  php server.php
 */
use OpenSwoole\Coroutine;
use OpenSwoole\Runtime;

if (!extension_loaded('openswoole')) {
    exit("The openswoole extension is required. Run the backend with Docker (see README).\n");
}

set_time_limit(0);
require __DIR__ . '/src/helpers.php';

$config = loadConfig();

Coroutine::set(['hook_flags' => Runtime::HOOK_ALL]);

Coroutine::run(function () use ($config) {
    $server = @stream_socket_server('tcp://' . $config['server_address'], $errno, $error);
    if (!$server) {
        echo "Could not listen on {$config['server_address']}: {$error}\n";
        return;
    }
    echo "Agent server listening on ws://{$config['server_address']}/api/chat\n";

    while (true) {
        $client = @stream_socket_accept($server, -1);
        if ($client) {
            Coroutine::create(fn() => handleClient($client, $config));
        }
    }
});

/** Runs in its own coroutine: WebSocket handshake, then the session. */
function handleClient($client, array $config): void
{
    try {
        $socket = WebSocket::accept($client);
        if (!$socket) {
            fclose($client);
            return;
        }
        if (parse_url($socket->path, PHP_URL_PATH) !== '/api/chat') {
            $socket->close();
            return;
        }
        (new AgentSession($socket, $config))->run();
    } catch (Throwable $e) {
        error_log('Session ended with an error: ' . $e->getMessage());
        if (is_resource($client)) {
            fclose($client);
        }
    }
}
