<?php

declare(strict_types=1);

namespace AidenKR\SocketAPI;

use Throwable;
use LogicException;
use pocketmine\event\EventPriority;
use pocketmine\event\plugin\PluginDisableEvent;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\ClosureTask;

final class SocketAPIHandler
{
    /** @var PluginBase|null */
    private static ?PluginBase $registered = null;

    /** @var array<int, SocketAPI> */
    protected static array $sockets = [];

    protected static bool $stopped = false;

    private function __construct() {}

    public static function register(PluginBase $plugin): void
    {
        $task = $plugin->getScheduler()->scheduleRepeatingTask(new ClosureTask(self::tick(...)), 1);

        try {
            $plugin->getServer()->getPluginManager()->registerEvent(PluginDisableEvent::class, function (PluginDisableEvent $event) use ($plugin, $task): void {
                if ($event->getPlugin() === $plugin) {
                    $task->cancel();
                    self::shutdown();
                }
            }, EventPriority::NORMAL, $plugin);
            self::$registered = $plugin;
        } catch (Throwable $error) {
            $task->cancel();
            throw $error;
        }
    }

    public static function isRegistered(): bool
    {
        return self::$registered instanceof PluginBase;
    }

    public static function getRegistered(): ?PluginBase
    {
        return self::$registered ?? null;
    }

    public static function manage(SocketAPI $socket): void
    {
        if (self::$stopped) {
            throw new LogicException("Socket handler has stopped");
        }
        self::$sockets[spl_object_id($socket)] = $socket;
    }

    public static function tick(): void
    {
        foreach (self::$sockets as $socket) {
            if (self::$stopped) {
                return;
            }
            $socket->tick();
        }
    }

    public static function shutdown(): void
    {
        self::$stopped = true;

        foreach (self::$sockets as $socket) {
            $socket->shutdown();
        }
        self::$sockets = [];
    }
}