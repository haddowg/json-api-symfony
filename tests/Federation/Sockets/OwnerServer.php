<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Federation\Sockets;

/**
 * A remote owner served by `php -S` on a free local port, running `owner.php` beside this
 * file.
 */
final class OwnerServer
{
    /** @var resource */
    private $process;

    public readonly string $baseUri;

    public function __construct(int $delayMs = 0)
    {
        $port = self::freePort();
        $process = \proc_open(
            [\PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/owner.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['OWNER_DELAY_MS' => (string) $delayMs],
        );
        if (!\is_resource($process)) {
            throw new \RuntimeException('Could not start an owner server.');
        }
        $this->process = $process;
        $this->baseUri = 'http://127.0.0.1:' . $port;

        $deadline = \microtime(true) + 5;
        while (\microtime(true) < $deadline) {
            $socket = @\fsockopen('127.0.0.1', $port, $code, $message, 0.1);
            if ($socket !== false) {
                \fclose($socket);

                return;
            }
            \usleep(20_000);
        }

        $this->stop();

        throw new \RuntimeException(\sprintf('The owner server on port %d did not start.', $port));
    }

    public function __destruct()
    {
        $this->stop();
    }

    public function stop(): void
    {
        if (\is_resource($this->process)) {
            \proc_terminate($this->process);
            \proc_close($this->process);
        }
    }

    private static function freePort(): int
    {
        $socket = \stream_socket_server('tcp://127.0.0.1:0', $code, $message);
        if ($socket === false) {
            throw new \RuntimeException('No free port: ' . $message);
        }
        $name = (string) \stream_socket_get_name($socket, false);
        \fclose($socket);

        return (int) \substr($name, (int) \strrpos($name, ':') + 1);
    }
}
