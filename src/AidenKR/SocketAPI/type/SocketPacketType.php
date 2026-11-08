<?php

declare(strict_types=1);

namespace AidenKR\SocketAPI\type;

interface SocketPacketType
{
    public const CONNECT = "connect";
    public const MESSAGE = "message";
    public const DISCONNECT = "disconnect";
    public const ERROR = "error";
}