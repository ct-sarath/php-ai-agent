<?php
/**
 * Agent server: one long-running PHP process.
 * The browser connects with a WebSocket to /api/chat; each connection
 * gets an AgentSession. Start it with:  php server.php
 */
set_time_limit(0);
require __DIR__ . '/src/helpers.php';

$config = loadConfig();
$server = @stream_socket_server('tcp://' . $config['server_address'], $errno, $error);
if (!$server) {
    exit("Could not listen on {$config['server_address']}: {$error}\n");
}
echo "Agent server listening on ws://{$config['server_address']}/api/chat\n";

$sessions = [];

while (true) {
    $read = [$server];
    foreach ($sessions as $session) {
        array_push($read, ...$session->streams());
    }
    $write = $except = null;
    if (@stream_select($read, $write, $except, null) === false) {
        continue;
    }

    foreach ($read as $stream) {
        if ($stream === $server) {
            $client = @stream_socket_accept($server, 5);
            $socket = $client ? WebSocket::accept($client) : null;
            if ($socket && parse_url($socket->path, PHP_URL_PATH) === '/api/chat') {
                $sessions[(int)$client] = new AgentSession($socket, $config);
            } elseif ($socket) {
                $socket->close();
            } elseif ($client) {
                fclose($client);
            }
            continue;
        }

        foreach ($sessions as $session) {
            if (in_array($stream, $session->streams(), true)) {
                $session->onReadable($stream);
                break;
            }
        }
    }

    foreach ($sessions as $id => $session) {
        if ($session->isClosed()) {
            $session->browser->close();
            unset($sessions[$id]);
        }
    }
}
