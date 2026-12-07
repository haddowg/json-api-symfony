<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Federation;

use haddowg\JsonApi\Remote\RemoteDocument;
use haddowg\JsonApi\Remote\RemoteRequest;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Sends reads to remote types' owners over HTTP with `symfony/http-client`. Each owner
 * name maps to a base URI and its own timeouts. Every request of one {@see send()} is
 * started before any response is read, and the responses are streamed together, so the
 * client runs them concurrently and reads each as it completes.
 *
 * A read can start earlier, through {@see start()}, and {@see progress()} moves it along
 * without waiting, so it is in flight while the caller does other work. A started read's
 * timeouts count from when {@see send()} waits for it, as they would had it started there:
 * `timeout` is the longest the wait may go without the owner sending anything, and
 * `max_duration` the longest the wait may take in all.
 *
 * A timeout or a failed connection answers status `0`; an owner's error status is
 * answered as it is, for {@see RemoteDocument::orFail()} to map.
 */
final class HttpRemoteTransport implements StartsRemoteReadsInterface, ResetInterface
{
    private const string IDLE = 'idle';

    private const string MORE = 'more';

    private const string DONE = 'done';

    private const string FAILED = 'failed';

    private readonly HttpClientInterface $client;

    /**
     * The reads {@see start()} started that no {@see send()} has taken yet, by request key.
     * A response is `null` when the read couldn't start.
     *
     * @var array<string, ResponseInterface|null>
     */
    private array $started = [];

    /**
     * The started responses a {@see progress()} saw finish, by object id: `true` once
     * the whole body arrived, `false` when the read failed.
     *
     * @var array<int, bool>
     */
    private array $finished = [];

    /**
     * @param array<string, array{base_uri: string, timeout?: float|null, max_duration?: float|null}> $owners owner name => its base URI and timeouts in seconds
     * @param HttpClientInterface|null                                                                $client the application's client, else a default one
     */
    public function __construct(
        private readonly array $owners,
        ?HttpClientInterface $client = null,
    ) {
        $this->client = $client ?? HttpClient::create();
    }

    public function __destruct()
    {
        $this->reset();
    }

    public function start(array $requests): void
    {
        foreach ($requests as $request) {
            $key = self::key($request);
            if (\array_key_exists($key, $this->started)) {
                continue;
            }
            try {
                // max_duration is applied by send(), so the time before it waits doesn't count.
                $this->started[$key] = $this->request($request, false);
            } catch (TransportExceptionInterface) {
                $this->started[$key] = null;
            }
        }

        $this->progress();
    }

    public function progress(): void
    {
        $open = [];
        foreach ($this->started as $response) {
            if ($response !== null && !isset($this->finished[\spl_object_id($response)])) {
                $open[] = $response;
            }
        }
        if ($open === []) {
            return;
        }

        // A zero timeout takes in whatever is ready and returns.
        foreach ($this->client->stream($open, 0.0) as $response => $chunk) {
            $state = self::take($response, $chunk);
            if ($state === self::DONE || $state === self::FAILED) {
                $this->finished[\spl_object_id($response)] = $state === self::DONE;
            }
        }
    }

    public function send(array $requests): array
    {
        $documents = [];
        /** @var array<int, array{response: ResponseInterface, index: int, idle: float, maxDuration: float|null}> $pending */
        $pending = [];
        $complete = [];
        foreach ($requests as $index => $request) {
            $key = self::key($request);
            $early = \array_key_exists($key, $this->started);
            try {
                $response = $early ? $this->started[$key] : $this->request($request, true);
            } catch (TransportExceptionInterface) {
                $response = null;
            }
            unset($this->started[$key]);
            if ($response === null) {
                $documents[$index] = new RemoteDocument($request, 0);

                continue;
            }

            $id = \spl_object_id($response);
            if (isset($this->finished[$id])) {
                if ($this->finished[$id]) {
                    $complete[$index] = $response;
                } else {
                    $documents[$index] = new RemoteDocument($request, 0);
                }
                unset($this->finished[$id]);

                continue;
            }

            $owner = $this->owners[$request->owner] ?? [];
            $pending[$id] = [
                'response' => $response,
                'index' => $index,
                'idle' => self::idleTimeout($owner['timeout'] ?? null),
                'maxDuration' => $early ? ($owner['max_duration'] ?? null) : null,
            ];
        }

        $failed = $this->wait($pending, $complete);
        foreach ($failed as $index) {
            $documents[$index] = new RemoteDocument($requests[$index], 0);
        }
        foreach ($complete as $index => $response) {
            try {
                $documents[$index] = RemoteDocument::fromJson($requests[$index], $response->getStatusCode(), $response->getContent(false));
            } catch (TransportExceptionInterface) {
                $documents[$index] = new RemoteDocument($requests[$index], 0);
            }
        }

        $answered = [];
        foreach ($requests as $index => $request) {
            $answered[] = $documents[$index] ?? new RemoteDocument($request, 0);
        }

        return $answered;
    }

    /**
     * Cancels every started read no {@see send()} took.
     */
    public function reset(): void
    {
        foreach ($this->started as $response) {
            $response?->cancel();
        }
        $this->started = [];
        $this->finished = [];
    }

    /**
     * Streams `$pending` until each completes, moving each finished response into
     * `$complete` by its request index, and returns the indices of the reads that failed or
     * ran out of time. Each read's clocks start now.
     *
     * @param array<int, array{response: ResponseInterface, index: int, idle: float, maxDuration: float|null}> $pending
     * @param array<int, ResponseInterface>                                                                   $complete
     *
     * @return list<int>
     */
    private function wait(array $pending, array &$complete): array
    {
        $now = self::now();
        $reads = [];
        foreach ($pending as $id => $read) {
            $reads[$id] = [
                'response' => $read['response'],
                'index' => $read['index'],
                'idle' => $read['idle'],
                'activity' => $now,
                'end' => $read['maxDuration'] !== null ? $now + $read['maxDuration'] : \INF,
            ];
        }

        $failed = [];
        while ($reads !== []) {
            $now = self::now();
            $slice = \INF;
            foreach ($reads as $id => $read) {
                $remaining = self::expiry($read) - $now;
                if ($remaining <= 0) {
                    $read['response']->cancel();
                    $failed[] = $read['index'];
                    unset($reads[$id]);

                    continue;
                }
                $slice = \min($slice, $remaining);
            }
            if ($reads === []) {
                break;
            }

            $seen = false;
            foreach ($this->client->stream(\array_column($reads, 'response'), $slice) as $response => $chunk) {
                $seen = true;
                $id = \spl_object_id($response);
                if (!isset($reads[$id])) {
                    continue;
                }
                $state = self::take($response, $chunk);
                if ($state === self::DONE) {
                    $complete[$reads[$id]['index']] = $response;
                    unset($reads[$id]);
                } elseif ($state === self::FAILED) {
                    $failed[] = $reads[$id]['index'];
                    unset($reads[$id]);
                } elseif ($state === self::MORE) {
                    $reads[$id]['activity'] = self::now();
                }

                // A read that runs out of time while another one streams is cut off here.
                $now = self::now();
                foreach ($reads as $read) {
                    if (self::expiry($read) <= $now) {
                        break 2;
                    }
                }
            }

            // The client has nothing more to say about any of them.
            if (!$seen) {
                foreach ($reads as $read) {
                    $failed[] = $read['index'];
                }
                $reads = [];
            }
        }

        return $failed;
    }

    /**
     * When a read runs out of time: its idle timeout after the last thing it received, or
     * its max duration, whichever comes first.
     *
     * @param array{idle: float, activity: float, end: float} $read
     */
    private static function expiry(array $read): float
    {
        return \min($read['activity'] + $read['idle'], $read['end']);
    }

    /**
     * Takes in one chunk and returns what it says of the read: {@see self::IDLE} for no news,
     * {@see self::MORE} when more of it arrived, {@see self::DONE} once the body is
     * complete, and {@see self::FAILED} when it failed.
     *
     * @return self::IDLE|self::MORE|self::DONE|self::FAILED
     */
    private static function take(ResponseInterface $response, ChunkInterface $chunk): string
    {
        try {
            if ($chunk->isTimeout()) {
                return self::IDLE;
            }
            // The chunk first, so a failed one throws here; then the status, which keeps
            // the client from throwing for an owner's error status.
            $last = $chunk->isLast();
            $response->getStatusCode();

            return $last ? self::DONE : self::MORE;
        } catch (TransportExceptionInterface) {
            $response->cancel();

            return self::FAILED;
        }
    }

    private function request(RemoteRequest $request, bool $maxDuration): ResponseInterface
    {
        $owner = $this->owners[$request->owner] ?? throw new \LogicException(\sprintf(
            'No base URI is configured for the owner "%s". Add it under json_api.federation.owners.',
            $request->owner,
        ));

        $options = ['headers' => ['Accept' => 'application/vnd.api+json', ...$request->headers]];
        if (($owner['timeout'] ?? null) !== null) {
            $options['timeout'] = $owner['timeout'];
        }
        if ($maxDuration && ($owner['max_duration'] ?? null) !== null) {
            $options['max_duration'] = $owner['max_duration'];
        }

        return $this->client->request('GET', \rtrim($owner['base_uri'], '/') . $request->uri(), $options);
    }

    /**
     * The owner's idle timeout, else the client's default: `default_socket_timeout`, with a
     * negative one read as two days, as `symfony/http-client` reads it.
     */
    private static function idleTimeout(?float $timeout): float
    {
        $timeout ??= (float) \ini_get('default_socket_timeout');

        return $timeout < 0 ? 172800.0 : $timeout;
    }

    private static function key(RemoteRequest $request): string
    {
        return $request->owner . "\0" . $request->uri() . "\0" . \serialize($request->headers);
    }

    private static function now(): float
    {
        return \hrtime(true) / 1e9;
    }
}
