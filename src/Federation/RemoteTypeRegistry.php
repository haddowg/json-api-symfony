<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Federation;

use haddowg\JsonApi\Remote\RemoteTypeDescriptor;
use haddowg\JsonApiBundle\Server\ServerProvider;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The remote types each server registers, read from the descriptor files named under
 * `json_api.federation.remote_types`, and the server the current request runs on.
 *
 * One data provider registry serves every server, and a type can be remote on one server
 * and owned by another in the same application. The remote provider asks this registry
 * which server a read is for before it claims a type.
 */
final class RemoteTypeRegistry
{
    /** @var array<string, array<string, RemoteTypeDescriptor>> */
    private array $loaded = [];

    /** @var list<string> */
    private array $scopes = [];

    /**
     * @param array<string, list<string>> $files server name => its descriptor files
     */
    public function __construct(
        private readonly array $files = [],
        private readonly ?RequestStack $requests = null,
    ) {}

    /**
     * Whether any server registers a remote type.
     */
    public function isEmpty(): bool
    {
        foreach ($this->files as $files) {
            if ($files !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * The names of the servers that register remote types.
     *
     * @return list<string>
     */
    public function servers(): array
    {
        return \array_keys(\array_filter($this->files, static fn(array $files): bool => $files !== []));
    }

    /**
     * The remote types `$server` registers, keyed by type.
     *
     * @return array<string, RemoteTypeDescriptor>
     */
    public function descriptors(string $server): array
    {
        if (!isset($this->loaded[$server])) {
            $descriptors = [];
            foreach ($this->files[$server] ?? [] as $file) {
                $descriptor = RemoteTypeDescriptor::fromFile($file);
                $descriptors[$descriptor->type] = $descriptor;
            }
            $this->loaded[$server] = $descriptors;
        }

        return $this->loaded[$server];
    }

    /**
     * The descriptor `$server` registers `$type` from, or `null` when the type isn't
     * remote there.
     */
    public function descriptor(string $server, string $type): ?RemoteTypeDescriptor
    {
        return $this->descriptors($server)[$type] ?? null;
    }

    /**
     * Whether any server registers `$type` as a remote type.
     */
    public function isRemoteAnywhere(string $type): bool
    {
        foreach (\array_keys($this->files) as $server) {
            if ($this->descriptor($server, $type) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Runs `$run` as work for `$server`, so the remote provider claims that server's
     * remote types outside a request, as a warmer checking one server at a time needs.
     *
     * @template T
     *
     * @param callable(): T $run
     *
     * @return T
     */
    public function on(string $server, callable $run): mixed
    {
        $this->scopes[] = $server;
        try {
            return $run();
        } finally {
            \array_pop($this->scopes);
        }
    }

    /**
     * The server {@see on()} runs work for, else the one the request being handled runs
     * on, or `null` outside both.
     */
    public function currentServer(): ?string
    {
        if ($this->scopes !== []) {
            return $this->scopes[\count($this->scopes) - 1];
        }

        $request = $this->requests?->getCurrentRequest();
        if ($request === null) {
            return null;
        }

        $name = $request->attributes->get('_jsonapi_server');

        return \is_string($name) && $name !== '' ? $name : ServerProvider::DEFAULT_SERVER;
    }
}
