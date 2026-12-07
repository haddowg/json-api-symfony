<?php

declare(strict_types=1);

// A remote owner for the socket tests, run with `php -S`. It answers `/campaigns` and
// `/invoices` filtered by id the way RecordingOwnersTransport does, after `?delay=`
// milliseconds, or OWNER_DELAY_MS when the read names none.

$uri = $_SERVER['REQUEST_URI'] ?? '';
$type = \trim((string) \parse_url(\is_string($uri) ? $uri : '', \PHP_URL_PATH), '/');
$delay = $_GET['delay'] ?? \getenv('OWNER_DELAY_MS');
\usleep(1000 * (\is_numeric($delay) ? (int) $delay : 0));

$filter = $_GET['filter'] ?? [];
$ids = \is_array($filter) && \is_string($filter['id'] ?? null) ? \explode(',', $filter['id']) : [];
$data = [];
foreach ($ids as $id) {
    if ($id === '') {
        continue;
    }
    $relationships = $type === 'campaigns'
        ? ['invoice' => ['data' => ['type' => 'invoices', 'id' => 'for-' . $id]]]
        : ['campaign' => ['data' => ['type' => 'campaigns', 'id' => 'for-' . $id]]];
    $data[] = ['type' => $type, 'id' => $id, 'attributes' => ['label' => $type . ' ' . $id], 'relationships' => $relationships];
}

\header('Content-Type: application/vnd.api+json');
echo \json_encode(['data' => $data], \JSON_THROW_ON_ERROR);
