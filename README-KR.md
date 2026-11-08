# SocketAPI
PocketMine-MP와 일반 PHP에서 쓸 수 있는 이벤트 기반 TCP 소켓 라이브러리입니다.

[English](README.md)

PocketMine-MP 5 또는 일반 PHP 8.2 이상이 필요합니다.

## PocketMine-MP

플러그인 빌드에 Virion을 포함합니다. `onEnable()`에서 Handler를 한 번 등록하고, 관리할 소켓 서버를 넘깁니다.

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

Handler는 PMMP 스케줄러에서 `tick()`을 호출하고, 플러그인이 비활성화되면 관리 중인 소켓을 닫습니다. 콜백은 메인 스레드에서 실행되므로 짧게 끝내는 편이 좋습니다.

## 일반 PHP

프로젝트의 오토로더로 라이브러리를 불러옵니다. 위와 같이 소켓을 만들고 콜백을 등록한 뒤, 루프를 직접 돌립니다.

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

## 콜백

| 이벤트 | 인자 |
| --- | --- |
| `connect` | `int $id`, `string $peer` |
| `message` | `int $id`, `string $payload` |
| `disconnect` | `int $id`, `string $reason` |
| `error` | `AidenKR\SocketAPI\runtime\SocketError $error` |

같은 이벤트에 `on()`을 다시 호출하면 기존 콜백을 교체합니다. 연결 처리 중 발생한 오류는 `error`로 전달됩니다. 작업명, 연결 ID, 메시지는 `getOperation()`, `getCID()`, `getMessage()`로 확인할 수 있습니다. 포트가 이미 사용 중인 경우처럼 시작 단계에서 실패하면 `start()`가 예외를 던집니다.

## 패킷 형식

메시지는 **4바이트 부호 없는 빅엔디언 본문 길이 + 본문**으로 구성됩니다. PHP 클라이언트에서는 `pack('N', strlen($payload)) . $payload`로 만들 수 있습니다.

본문은 최대 64 KiB입니다. `send()`는 송신 큐에 넣으며, 상대가 받았는지 확인하는 기능은 없습니다. 연결은 인증 없는 평문 IPv4 TCP이므로 루프백이나 신뢰할 수 있는 네트워크에서 사용하세요.
