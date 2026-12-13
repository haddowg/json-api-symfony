<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Action;

use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Response\AcceptedResponse;
use haddowg\JsonApi\Response\DataResponse;
use haddowg\JsonApi\Response\MetaResponse;
use haddowg\JsonApi\Response\NoContentResponse;
use haddowg\JsonApi\Response\RawResponse;
use haddowg\JsonApi\Response\SeeOtherResponse;
use haddowg\JsonApi\Serializer\SerializerInterface;
use haddowg\JsonApi\Server\ResolvingServerInterface;
use haddowg\JsonApiBundle\DataPersister\AfterCommit;
use haddowg\JsonApiBundle\DataPersister\BeforeCommitValidation;

/**
 * The resolved context handed to an {@see ActionHandlerInterface::handle()}.
 * It carries everything the handler needs without
 * threading the server: the resolving {@see ResolvingServerInterface}, the
 * {@see ActionDescriptor}, the resolved {@see $entity} (resource scope; `null` for
 * collection scope), the hydrated {@see $input} (Document mode; `null` otherwise),
 * the {@see JsonApiRequestInterface} (always — the raw body + uploaded files for a
 * Raw-input action) and the {@see QueryParameters}.
 *
 * {@see serializer()} resolves the `outputType` serializer once, and the
 * convenience factories {@see data()}/{@see meta()}/{@see noContent()} pre-wire it,
 * so the handler returns a response in one call.
 *
 * {@see filtered()} hands a collection-scope action that takes its type's filters the
 * rows those filters select, {@see afterCommit()} defers work until the action's
 * writes have committed, and {@see validateBeforeCommit()} checks an entity the action
 * changed before they commit.
 */
final readonly class ActionContext
{
    /**
     * The request attribute carrying the {@see ActionInput} the body was read in.
     *
     * @internal
     */
    public const string INPUT_ATTRIBUTE = '_jsonapi_action_input';

    /**
     * The request attribute carrying the media type the request body matched.
     *
     * @internal
     */
    public const string REQUEST_MEDIA_TYPE_ATTRIBUTE = '_jsonapi_action_request_media_type';

    /**
     * The request attribute carrying the response media type the `Accept` header picked.
     *
     * @internal
     */
    public const string RESPONSE_MEDIA_TYPE_ATTRIBUTE = '_jsonapi_action_response_media_type';

    public function __construct(
        private ResolvingServerInterface $server,
        private ActionDescriptor $descriptor,
        private ?object $entity,
        private ?object $input,
        private JsonApiRequestInterface $request,
        private QueryParameters $queryParameters,
        private ?\Closure $filtered = null,
        private ?AfterCommit $afterCommit = null,
        private ?BeforeCommitValidation $beforeCommit = null,
    ) {}

    /**
     * Checks `$entity` before the action's transaction commits, through its type's
     * {@see \haddowg\JsonApiBundle\Hook\ValidatesBeforeCommitInterface} and the
     * {@see \haddowg\JsonApiBundle\Event\BeforeCommitEvent}, once the handler has returned.
     * A failed check rolls back everything the action wrote. Only an action called with
     * `POST`, `PATCH`, `PUT` or `DELETE` on a transactional persister has a transaction to
     * roll back; from any other, a queued entity fails the request with a `\LogicException`.
     *
     * A context built by hand, as in a unit test of the handler, has no write to wait for,
     * so the call does nothing.
     */
    public function validateBeforeCommit(object $entity): void
    {
        $this->beforeCommit?->queue($entity, $this->request);
    }

    /**
     * Runs the callback once the action's transaction commits, after `AfterActionEvent`;
     * a rollback drops it. A `GET` action, or one with no transactional persister, runs it
     * once the handler returns without throwing. Use it to queue work that must only see
     * what the action committed. See {@see AfterCommit}.
     *
     * @param callable(): mixed $callback
     */
    public function afterCommit(callable $callback): void
    {
        if ($this->afterCommit === null) {
            // A context built by hand, as in a unit test of the handler, has no write to wait for.
            $callback();

            return;
        }

        $this->afterCommit->register($callback);
    }

    /**
     * The rows of the mount type the request's `filter[…]` parameters select, for a
     * collection-scope action declared with `filters`. The parameters were validated and
     * the type's collection read gate passed before the handler ran. Nothing is read
     * until the handler asks the returned {@see FilteredCollection}.
     *
     * @throws \LogicException when the action takes no filters, or the mount type's data
     *                         provider cannot query a filtered collection
     */
    public function filtered(): FilteredCollection
    {
        if ($this->filtered === null) {
            throw new \LogicException(\sprintf(
                'The "%s" action on type "%s" takes no filters, so it has no filtered collection. Declare #[AsJsonApiAction(filters: true)] on a collection-scope action to take the type\'s filters.',
                $this->descriptor->path,
                $this->descriptor->type,
            ));
        }

        $filtered = ($this->filtered)();
        \assert($filtered instanceof FilteredCollection);

        return $filtered;
    }

    /**
     * The resolved entity for a resource-scope action (fetched via the type's
     * `DataProvider` before the handler runs), or `null` for a collection-scope
     * action.
     */
    public function entity(): ?object
    {
        return $this->entity;
    }

    /**
     * The hydrated input object for a {@see ActionInput::Document} action (the
     * request document validated then hydrated into a fresh `inputType` instance),
     * or `null` for a {@see ActionInput::None}/{@see ActionInput::Raw} action.
     */
    public function input(): ?object
    {
        return $this->input;
    }

    /**
     * The originating JSON:API request — always present; for a
     * {@see ActionInput::Raw} action this exposes the raw body and the uploaded
     * files (via the PSR-7 `getBody()`/`getUploadedFiles()` it extends).
     */
    /**
     * The media type of the request body, without parameters, as matched against the
     * action's accepted types: `text/csv` for a CSV upload to an action accepting
     * `text/*`. Null when the request has no body.
     */
    public function requestMediaType(): ?string
    {
        $mediaType = $this->request->getAttribute(self::REQUEST_MEDIA_TYPE_ATTRIBUTE);

        return \is_string($mediaType) ? $mediaType : null;
    }

    /**
     * The media type the response must be sent in, picked from the action's declared
     * responses by the request's `Accept` header: `application/vnd.api+json` for a
     * JSON:API answer, or a raw result's type such as `text/csv`.
     */
    public function responseMediaType(): ?string
    {
        $mediaType = $this->request->getAttribute(self::RESPONSE_MEDIA_TYPE_ATTRIBUTE);

        return \is_string($mediaType) ? $mediaType : null;
    }

    /**
     * The typed top-level `meta` the call sent, validated against what the handler declares
     * for the method through
     * {@see \haddowg\JsonApi\Resource\DeclaresActionRequestMetaInterface::requestDocumentMeta()}.
     * Empty when it declares nothing for the method.
     *
     * @return array<string, mixed>
     */
    public function requestMeta(): array
    {
        return \haddowg\JsonApi\Resource\WrittenMeta::of($this->request)->document;
    }

    /**
     * The typed `meta` the call sent: its top-level `meta`, and for a document input its
     * resource object's `data.meta`, validated against the input type's `resourceMeta()`.
     */
    public function writtenMeta(): \haddowg\JsonApi\Resource\WrittenMeta
    {
        return \haddowg\JsonApi\Resource\WrittenMeta::of($this->request);
    }

    public function request(): JsonApiRequestInterface
    {
        return $this->request;
    }

    public function queryParameters(): QueryParameters
    {
        return $this->queryParameters;
    }

    public function server(): ResolvingServerInterface
    {
        return $this->server;
    }

    /**
     * The serializer for the action's `outputType` (defaulting to the mount type) —
     * the serializer every {@see DataResponse}/{@see MetaResponse} the handler
     * returns should render through.
     */
    public function serializer(): SerializerInterface
    {
        return $this->server->serializerFor($this->descriptor->outputType);
    }

    /**
     * A {@see DataResponse} rendering `$data` through the `outputType` serializer —
     * a single resource document for an object, a collection document for an
     * iterable.
     *
     * @param object|iterable<mixed> $data
     */
    public function data(object|iterable $data): DataResponse
    {
        $serializer = $this->serializer();

        return \is_iterable($data)
            ? DataResponse::fromCollection($data, $serializer)
            : DataResponse::fromResource($data, $serializer);
    }

    /**
     * A meta-only {@see MetaResponse} seeded with `$meta`.
     *
     * @param array<string, mixed> $meta
     */
    public function meta(array $meta): MetaResponse
    {
        return MetaResponse::fromMeta($meta);
    }

    /**
     * A bodyless `204` {@see NoContentResponse}.
     */
    public function noContent(): NoContentResponse
    {
        return NoContentResponse::create();
    }

    /**
     * A `202 Accepted` {@see AcceptedResponse} for an action that queues its work
     * rather than completing it inline: `$contentLocation` is the URL of the job
     * resource the client polls. Pass `$job` to render it as the `202` body's `data`
     * (through the action's `outputType` serializer); omit it for a meta-only status
     * document. Chain `->withRetryAfter()` / `->withMeta()` for the poll hint / status.
     */
    public function accepted(string $contentLocation, ?object $job = null): AcceptedResponse
    {
        $response = $job !== null
            ? AcceptedResponse::forResource($job, $this->serializer())
            : AcceptedResponse::fromMeta([]);

        return $response->withContentLocation($contentLocation);
    }

    /**
     * A raw (non-JSON:API) body, sent as it is: a string, a stream resource or a PSR-7
     * stream. The media type defaults to the one the request negotiated, and must be
     * one of the action's declared raw results.
     *
     * @param string|resource|\Psr\Http\Message\StreamInterface $body
     * @param array<string, string>                              $headers such as `Content-Disposition`
     */
    public function raw(mixed $body, ?string $mediaType = null, int $status = 200, array $headers = []): RawResponse
    {
        return new RawResponse($body, $mediaType ?? $this->responseMediaType() ?? 'application/octet-stream', $status, $headers);
    }

    /**
     * A `303 See Other` {@see SeeOtherResponse} pointing the client at `$location`, such
     * as a finished job's result. From an action that declares `SeeOther` with a media
     * type it is the URL the action hands out, such as a short-lived download link, and
     * a request preferring JSON:API gets it as a `200` location document instead.
     * `$expiresAt` is when that URL stops working.
     */
    public function seeOther(string $location, ?\DateTimeInterface $expiresAt = null): SeeOtherResponse
    {
        return SeeOtherResponse::to($location, $expiresAt);
    }
}
