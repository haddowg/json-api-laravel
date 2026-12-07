<?php

declare(strict_types=1);

// A router script for `php -S`: answers `GET /campaigns` and `GET /invoices` with the
// resources `filter[id]` names, as the RecordingOwnersTransport does, after sleeping for
// OWNER_DELAY_MS milliseconds. Each request is logged to OWNER_LOG, when set, as it arrives.

$uri = $_SERVER['REQUEST_URI'] ?? '';
$log = \getenv('OWNER_LOG');
if (\is_string($log) && $log !== '') {
    \file_put_contents($log, (\is_string($uri) ? $uri : '') . "\n", \FILE_APPEND);
}

\usleep((int) (\getenv('OWNER_DELAY_MS') ?: 0) * 1000);

$type = \trim((string) \parse_url(\is_string($uri) ? $uri : '', \PHP_URL_PATH), '/');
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
echo \json_encode(['data' => $data]);
