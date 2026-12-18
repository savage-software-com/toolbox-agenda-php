<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda\Tests\Support;

use RuntimeException;

/**
 * PHP's built-in web server with Support/echo-server.php, for the tests
 * that need a real HTTP server or a real web SAPI.
 */
final class BuiltInServer
{
    /** @var resource|null one process: no workers, which would outlive it */
    private static $process = null;

    private static string $base = '';

    /**
     * The address of the server, started when it does not run yet.
     */
    public static function start(): string
    {
        if (self::$process !== null) {
            return self::$base;
        }

        $port = self::freePort();

        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/echo-server.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('PHP\'s built-in server did not start');
        }

        self::$process = $process;
        self::$base = 'http://127.0.0.1:' . $port;

        $until = microtime(true) + 10;
        while (microtime(true) < $until) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
            if (is_resource($socket)) {
                fclose($socket);

                return self::$base;
            }

            usleep(50_000);
        }

        self::stop();

        throw new RuntimeException('PHP\'s built-in server did not listen');
    }

    public static function stop(): void
    {
        if (self::$process !== null) {
            proc_terminate(self::$process);
            proc_close(self::$process);
            self::$process = null;
        }
    }

    /**
     * A port nothing listens on now.
     */
    public static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new RuntimeException('no free port');
        }

        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
