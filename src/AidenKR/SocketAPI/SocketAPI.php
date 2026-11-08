<?php

declare(strict_types=1);

namespace AidenKR\SocketAPI;

use AidenKR\SocketAPI\runtime\SocketError;
use Closure;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final class SocketAPI
{
    public const MAX_PACKET_BYTES = 65_536;

    private const MAX_CONNECTIONS = 32;
    private const MAX_ACCEPTS_PER_TICKS = 4;
    private const HEADER_BYTES = 4;
    private const PACKETS_PER_CONNECTION_PER_TICK = 4;
    private const IO_BYTES = 8_192;
    private const MAX_BUFFER_BYTES = self::MAX_PACKET_BYTES + self::HEADER_BYTES + self::IO_BYTES;

    private bool $stopped = false;
    private int $nextConnectionId = 1;

    /** @var resource|null */
    private $listener = null;

    /** @var array<string, Closure> */
    protected array $callbacks = [];

    /** @var array<int, array{stream: resource, input: string, output: string, eof: bool}> */
    protected array $connections = [];

    public function __construct(
        protected readonly string $address,
        protected readonly int $port,
    ) {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new InvalidArgumentException('Expected a valid IPv4 address');
        }

        if ($port < 1 || $port > 65_535) {
            throw new InvalidArgumentException('Port must be between 1 and 65535');
        }
    }

    public static function create(string $address, int $port): self
    {
        return new self($address, $port);
    }

    public function on(string $event, Closure $callback): void
    {
        if (!in_array($event, ['connect', 'message', 'disconnect', 'error'], true)) {
            throw new InvalidArgumentException('Invalid Event: ' . $event);
        }
        $this->callbacks[$event] = $callback;
    }

    public function start(): void
    {
        if ($this->stopped || $this->listener !== null) {
            throw new LogicException('Socket server cannot be started');
        }

        $endpoint = "tcp://{$this->address}:{$this->port}";
        $listener = stream_socket_server($endpoint, $code, $message);

        if ($listener === false) {
            throw new RuntimeException("Cannot listen on {$endpoint}: {$message}", $code);
        }

        if (!stream_set_blocking($listener, false)) {
            fclose($listener);
            throw new RuntimeException('Cannot set listener to non-blocking mode');
        }
        $this->listener = $listener;
    }

    public function shutdown(): void
    {
        $this->stopped = true;

        if ($this->listener !== null) {
            fclose($this->listener);
            $this->listener = null;
        }

        foreach (array_keys($this->connections) as $id) {
            $this->closeConnection($id);
        }
        $this->callbacks = [];
    }

    public function closeConnection(int $id): void
    {
        $connection = $this->connections[$id] ?? null;

        if ($connection === null) {
            return;
        }
        unset($this->connections[$id]);
        fclose($connection['stream']);
    }

    public function readConnection(int $id): void
    {
        $connection = $this->connections[$id] ?? null;

        if ($connection === null) {
            return;
        }

        $available = self::MAX_BUFFER_BYTES - strlen($connection['input']);

        if (!$connection['eof'] && $available > 0) {
            $chunk = fread($connection['stream'], min(self::IO_BYTES, $available));

            if ($chunk === false) {
                $this->failConnection($id, 'read', 'Socket read failed');
                return;
            }
            $this->connections[$id]['input'] .= $chunk;
            $this->connections[$id]['eof'] = feof($connection['stream']);
        }

        for ($i = 0; $i < self::PACKETS_PER_CONNECTION_PER_TICK; $i++) {
            $connection = $this->connections[$id] ?? null;

            if ($connection === null) {
                return;
            }

            $input = $connection['input'];
            $inputBytes = strlen($input);

            if ($inputBytes < self::HEADER_BYTES) {
                if ($inputBytes > 0 && $connection['eof']) {
                    $this->failConnection($id, 'decode', 'Incomplete packet header');
                }
                return;
            }

            $length = unpack('Nlength', $input)['length'];
            if ($length > self::MAX_PACKET_BYTES) {
                $this->failConnection($id, 'decode', 'Packet exceeds the maximum size');
                return;
            }

            $packetBytes = self::HEADER_BYTES + $length;

            if ($inputBytes < $packetBytes) {
                if ($connection['eof']) {
                    $this->failConnection($id, 'decode', 'Incomplete packet body');
                }
                return;
            }
            $payload = substr($input, self::HEADER_BYTES, $length);
            $this->connections[$id]['input'] = substr($input, $packetBytes);
            ($this->callbacks['message'] ?? null)?->__invoke($id, $payload);
        }
    }

    public function acceptConnections(): void
    {
        for ($i = 0; $i < self::MAX_ACCEPTS_PER_TICKS; $i++) {
            if ($this->listener === null || count($this->connections) >= self::MAX_CONNECTIONS) {
                return;
            }

            $stream = @stream_socket_accept($this->listener, 0, $peer);

            if ($stream === false) {
                return;
            }

            $id = $this->nextConnectionId++;

            if (!stream_set_blocking($stream, false)) {
                fclose($stream);
                ($this->callbacks['error'] ?? null)?->__invoke(new SocketError('accept', 'Cannot set connection to non-blocking mode', (string) $id),);
                continue;
            }

            $this->connections[$id] = [
                'stream' => $stream,
                'input' => '',
                'output' => '',
                'eof' => false,
            ];
            ($this->callbacks['connect'] ?? null)?->__invoke($id, $peer ?? '');
        }
    }

    public function disconnect(int $id, string $reason = 'local close'): void
    {
        if (!isset($this->connections[$id])) {
            return;
        }
        $this->closeConnection($id);
        ($this->callbacks['disconnect'] ?? null)?->__invoke($id, $reason);
    }

    public function flushConnection(int $id): void
    {
        $connection = $this->connections[$id] ?? null;

        if ($connection === null || $connection['output'] === '') {
            return;
        }

        $output = $connection['output'];
        $written = fwrite($connection['stream'], substr($output, 0, self::IO_BYTES));

        if ($written === false) {
            $this->failConnection($id, 'write', 'Socket write failed');
            return;
        }

        if ($written > 0) {
            $this->connections[$id]['output'] = substr($output, $written);
        }
    }

    public function failConnection(int $id, string $operation, string $message): void
    {
        if (!isset($this->connections[$id])) return;

        $this->closeConnection($id);

        try {
            ($this->callbacks['error'] ?? null)?->__invoke(new SocketError($operation, $message, (string) $id),);
        } finally {
            ($this->callbacks['disconnect'] ?? null)?->__invoke($id, "{$operation}_error");
        }
    }

    public function send(int $id, string $payload): void
    {
        if (!isset($this->connections[$id])) {
            throw new RuntimeException("Unknown connection: {$id}");
        }

        $length = strlen($payload);

        if ($length > self::MAX_PACKET_BYTES) {
            throw new InvalidArgumentException('Packet exceeds the maximum size');
        }

        $queuedBytes = strlen($this->connections[$id]['output']);

        if ($queuedBytes + self::HEADER_BYTES + $length > self::MAX_BUFFER_BYTES) {
            throw new RuntimeException("Send queue is full for connection {$id}");
        }

        $this->connections[$id]['output'] .= pack('N', $length) . $payload;
    }

    public function tick(): void
    {
        if ($this->listener === null) {
            return;
        }

        $this->acceptConnections();

        foreach (array_keys($this->connections) as $id) {
            $this->readConnection($id);
            $this->flushConnection($id);

            $connection = $this->connections[$id] ?? null;

            if ($connection !== null && $connection['eof'] && $connection['input'] === '' && $connection['output'] === '') {
                $this->disconnect($id, 'peer_closed');
            }
        }
    }
}