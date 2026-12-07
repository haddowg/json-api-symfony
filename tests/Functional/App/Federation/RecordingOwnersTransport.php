<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Federation;

use haddowg\JsonApi\Remote\RemoteDocument;
use haddowg\JsonApi\Remote\RemoteRequest;
use haddowg\JsonApi\Remote\RemoteTransportInterface;

/**
 * Answers `crm`'s campaigns and `billing`'s invoices in process from the ids each read
 * names, and records when each read starts and completes. Like the HTTP transport, it starts every read of one call before
 * it completes any.
 */
final class RecordingOwnersTransport implements RemoteTransportInterface
{
    /** @var list<string> */
    public array $events = [];

    public int $calls = 0;

    public function send(array $requests): array
    {
        ++$this->calls;
        foreach ($requests as $request) {
            $this->events[] = 'start ' . $request->owner . ' ' . \urldecode($request->uri());
        }

        $documents = [];
        foreach ($requests as $request) {
            $documents[] = $this->answer($request);
            $this->events[] = 'complete ' . $request->owner . ' ' . \urldecode($request->uri());
        }

        return $documents;
    }

    public function reset(): void
    {
        $this->events = [];
        $this->calls = 0;
    }

    private function answer(RemoteRequest $request): RemoteDocument
    {
        $type = (string) $request->type;
        $ids = \explode(',', $request->query['filter[id]'] ?? '');
        $data = [];
        foreach ($ids as $id) {
            if ($id === '') {
                continue;
            }
            // Each campaign links the invoice "for-{id}" and each invoice the campaign
            // "for-{id}", ids no first read returns.
            $relationships = $type === 'campaigns'
                ? ['invoice' => ['data' => ['type' => 'invoices', 'id' => 'for-' . $id]]]
                : ['campaign' => ['data' => ['type' => 'campaigns', 'id' => 'for-' . $id]]];
            $data[] = ['type' => $type, 'id' => $id, 'attributes' => ['label' => $type . ' ' . $id], 'relationships' => $relationships];
        }

        return new RemoteDocument($request, 200, ['data' => $data]);
    }
}
