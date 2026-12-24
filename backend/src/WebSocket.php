<?php
/**
 * Minimal RFC 6455 WebSocket connection in plain PHP.
 *
 * Used for both links:
 *  - browser <-> PHP   (server side, created with accept())
 *  - PHP <-> OpenAI    (client side, created with connect())
 *
 * Runs under OpenSwoole's runtime hooks: fread/fwrite on the stream pause only
 * the calling coroutine. One coroutine reads (read()), others may write, so
 * writes take a lock and close() leaves the final fclose() to the reader.
 */
use OpenSwoole\Coroutine\Channel;

class WebSocket
{
    public bool $closed = false;
    public string $path = '';

    private string $buffer = '';
    private string $fragments = '';
    private bool $reading = false;        // a coroutine is waiting in fread()
    private ?Channel $writeLock = null;   // one frame written at a time

    /** @param resource $stream */
    private function __construct(public $stream, private bool $isClient)
    {
    }

    /** Complete the HTTP upgrade for an incoming browser connection. */
    public static function accept($stream): ?self
    {
        stream_set_timeout($stream, 5);
        $request = self::readHttpHead($stream);

        if ($request === null || !preg_match('/^Sec-WebSocket-Key:\s*(\S+)/mi', $request['head'], $key)) {
            @fwrite($stream, "HTTP/1.1 400 Bad Request\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            return null;
        }

        $accept = base64_encode(sha1($key[1] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        fwrite($stream, "HTTP/1.1 101 Switching Protocols\r\n"
            . "Upgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Accept: {$accept}\r\n\r\n");

        $socket = new self($stream, false);
        $socket->path = explode(' ', $request['head'])[1] ?? '';
        $socket->buffer = $request['rest'];
        return $socket;
    }

    /** Open a client connection, e.g. to wss://api.openai.com/v1/responses. */
    public static function connect(string $url, array $headers = []): self
    {
        $parts = parse_url($url);
        $secure = ($parts['scheme'] ?? '') === 'wss';
        $host = $parts['host'] ?? '';
        $port = $parts['port'] ?? ($secure ? 443 : 80);
        $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');

        $stream = @stream_socket_client(
            ($secure ? 'tls' : 'tcp') . "://{$host}:{$port}",
            $errno,
            $error,
            15
        );
        if (!$stream) {
            throw new RuntimeException("Could not connect to {$host}: {$error}");
        }
        stream_set_timeout($stream, 15);

        $lines = array_merge([
            "GET {$path} HTTP/1.1",
            "Host: {$host}",
            'Upgrade: websocket',
            'Connection: Upgrade',
            'Sec-WebSocket-Key: ' . base64_encode(random_bytes(16)),
            'Sec-WebSocket-Version: 13',
        ], $headers);
        fwrite($stream, implode("\r\n", $lines) . "\r\n\r\n");

        $response = self::readHttpHead($stream);
        if ($response === null || !preg_match('#^HTTP/1\.1 101#', $response['head'])) {
            $status = $response ? strtok($response['head'], "\r\n") : 'no response';
            $body = $response ? trim(substr($response['rest'], 0, 500)) : '';
            fclose($stream);
            throw new RuntimeException("WebSocket handshake with {$host} failed ({$status}) {$body}");
        }

        $socket = new self($stream, true);
        $socket->buffer = $response['rest'];
        return $socket;
    }

    /**
     * Wait for data (pausing only this coroutine) and return the complete
     * text messages it finished. Returns [] on a read timeout; keep calling
     * until $closed is true.
     */
    public function read(): array
    {
        // Frames that arrived together with the HTTP handshake need no wait.
        $messages = $this->closed ? [] : $this->takeMessages();

        if (!$messages && !$this->closed) {
            $this->reading = true;
            $chunk = @fread($this->stream, 65536);
            $this->reading = false;

            if (is_string($chunk) && $chunk !== '') {
                $this->buffer .= $chunk;
                $messages = $this->closed ? [] : $this->takeMessages();
            } elseif ($chunk === false || feof($this->stream)) {
                $this->closed = true;   // peer went away; '' without EOF is a timeout
            }
        }

        if ($this->closed) {
            $this->release();   // the reader owns the final fclose()
        }
        return $messages;
    }

    public function sendJson(array $data): void
    {
        $this->sendFrame(0x1, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Send a close frame and end the connection. Safe to call from any
     * coroutine: if another one is waiting in read(), the socket is shut down
     * to wake it, and that reader closes the stream.
     */
    public function close(): void
    {
        $this->sendFrame(0x8, '');   // no-op if the peer already went away
        $this->closed = true;
        if (!is_resource($this->stream)) {
            return;
        }
        if ($this->reading) {
            @stream_socket_shutdown($this->stream, STREAM_SHUT_RDWR);
        } else {
            $this->release();
        }
    }

    private function release(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }

    /** Parse buffered frames, answer pings, and return finished messages. */
    private function takeMessages(): array
    {
        $messages = [];
        while (($frame = $this->nextFrame()) !== null) {
            [$final, $opcode, $payload] = $frame;

            if ($opcode === 0x8) {          // close
                $this->close();
                break;
            }
            if ($opcode === 0x9) {          // ping
                $this->sendFrame(0xA, $payload);
                continue;
            }
            if ($opcode === 0xA) {          // pong
                continue;
            }

            $this->fragments .= $payload;   // text, binary or continuation
            if ($final) {
                $messages[] = $this->fragments;
                $this->fragments = '';
            }
        }

        return $messages;
    }

    private function sendFrame(int $opcode, string $payload): void
    {
        if ($this->closed) {
            return;
        }

        $size = strlen($payload);
        $maskBit = $this->isClient ? 0x80 : 0;   // clients must mask, servers must not

        $frame = chr(0x80 | $opcode);
        if ($size < 126) {
            $frame .= chr($maskBit | $size);
        } elseif ($size < 65536) {
            $frame .= chr($maskBit | 126) . pack('n', $size);
        } else {
            $frame .= chr($maskBit | 127) . pack('J', $size);
        }

        if ($this->isClient) {
            $mask = random_bytes(4);
            $frame .= $mask;
            $payload ^= str_repeat($mask, intdiv($size + 3, 4));
        }

        // Several coroutines may send on one socket (e.g. a pong from the
        // reader while the session streams tokens): write one frame at a time.
        $this->writeLock ??= new Channel(1);
        $this->writeLock->push(true);
        try {
            $data = $frame . $payload;
            while ($data !== '' && !$this->closed) {
                // A hooked fwrite() waits for buffer space, so 0 or false
                // means the write timed out or the peer went away.
                $written = @fwrite($this->stream, $data);
                if (!$written) {
                    $this->closed = true;
                    break;
                }
                $data = substr($data, $written);
            }
        } finally {
            $this->writeLock->pop();
        }
    }

    /** @return array{0: bool, 1: int, 2: string}|null [final, opcode, payload] */
    private function nextFrame(): ?array
    {
        $length = strlen($this->buffer);
        if ($length < 2) {
            return null;
        }

        $first = ord($this->buffer[0]);
        $second = ord($this->buffer[1]);
        $size = $second & 0x7F;
        $offset = 2;

        if ($size === 126) {
            if ($length < 4) return null;
            $size = unpack('n', substr($this->buffer, 2, 2))[1];
            $offset = 4;
        } elseif ($size === 127) {
            if ($length < 10) return null;
            $size = unpack('J', substr($this->buffer, 2, 8))[1];
            $offset = 10;
        }

        $mask = '';
        if ($second & 0x80) {
            if ($length < $offset + 4) return null;
            $mask = substr($this->buffer, $offset, 4);
            $offset += 4;
        }

        if ($length < $offset + $size) {
            return null;
        }

        $payload = substr($this->buffer, $offset, $size);
        $this->buffer = substr($this->buffer, $offset + $size);
        if ($mask !== '') {
            $payload ^= str_repeat($mask, intdiv($size + 3, 4));
        }

        return [($first & 0x80) !== 0, $first & 0x0F, $payload];
    }

    /** @return array{head: string, rest: string}|null */
    private static function readHttpHead($stream): ?array
    {
        $data = '';
        while (!str_contains($data, "\r\n\r\n")) {
            $chunk = fread($stream, 8192);
            if ($chunk === false || $chunk === '' || strlen($data) > 65536) {
                return null;
            }
            $data .= $chunk;
        }
        [$head, $rest] = explode("\r\n\r\n", $data, 2);
        return ['head' => $head, 'rest' => $rest];
    }
}
