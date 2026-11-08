# SocketAPI
An event-driven TCP socket library for PocketMine-MP and standalone PHP._

[한국어](README-KR.md)

Requires PocketMine-MP 5 or standalone PHP 8.2+.

## PocketMine-MP

Include the virion in your plugin build. In `onEnable()`, register the handler once and pass it the socket server you want it to manage.

```php
use AidenKR\SocketAPI\SocketAPI;
use AidenKR\SocketAPI\pmmp\SocketAPIHandler;

protected function onEnable(): void
{
    $handler = SocketAPIHandler::register($this);
    $socket = SocketAPI::create('127.0.0.1', 8080);

    $socket->on('message', static function (int $id, string $payload) use ($socket): void {
        if ($payload === 'ping') {
            $socket->send($id, 'pong');
        }
    });

    SocketAPIHandler::manage($socket);
    $socket->start();
}
```

The handler calls `tick()` from the PMMP scheduler and closes managed sockets when the plugin is disabled. Callbacks run on the main thread, so keep them short.

## Standalone PHP

Load the library through your autoloader. Create the socket and register callbacks as above, then run the loop yourself.

```php
$socket->start();

try {
    while (true) {
        $socket->tick();
        usleep(10_000);
    }
} finally {
    $socket->shutdown();
}
```

## Callbacks

| Event | Arguments |
| --- | --- |
| `connect` | `int $id`, `string $peer` |
| `message` | `int $id`, `string $payload` |
| `disconnect` | `int $id`, `string $reason` |
| `error` | `AidenKR\SocketAPI\runtime\SocketError $error` |

Calling `on()` again for the same event replaces its callback. Connection errors are passed to `error`. Use `getOperation()`, `getCID()`, and `getMessage()` to read the details. Failures such as a port already being in use are thrown from `start()`.

## Wire format

Each message starts with a 4-byte unsigned big-endian payload length, followed by the payload bytes. For example, a PHP client can build a frame with `pack('N', strlen($payload)) . $payload`.

The payload limit is 64 KiB. `send()` queues a frame for a later tick. It does not confirm that the peer received it. Connections use plain IPv4 TCP without authentication, so keep the listener on loopback or a trusted network.
