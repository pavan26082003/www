<?php

error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
@ini_set('memory_limit', '2048M');


header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, If-None-Match, If-Modified-Since, Cache-Control');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-cache, max-age=0, must-revalidate');
header('Vary: Accept-Encoding, If-None-Match');

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/schema_http_helpers.php';
require_once __DIR__ . '/schema_compact_helpers.php';

if (!isset($db)) {
    echo json_encode([
        'status' => false,
        'message' => 'Database not available',
    ]);
    exit();
}

$generatorCandidates = [
    dirname(__DIR__) . '/app/services/DeviceUiSchemaGenerator.php',
    dirname(__DIR__) . '/app/Services/DeviceUiSchemaGenerator.php',
];
foreach ($generatorCandidates as $generatorFile) {
    if (!is_file($generatorFile)) {
        continue;
    }
    require_once $generatorFile;
    if (class_exists('\\App\\Services\\DeviceUiSchemaGenerator', false)) {
        \App\Services\DeviceUiSchemaGenerator::raiseMemoryLimit();
    }
    break;
}

$slicerCandidates = [
    dirname(__DIR__) . '/app/services/DeviceUiSchemaPageSlicer.php',
    dirname(__DIR__) . '/app/Services/DeviceUiSchemaPageSlicer.php',
];
foreach ($slicerCandidates as $slicerFile) {
    if (!is_file($slicerFile)) {
        continue;
    }
    require_once $slicerFile;
    break;
}

$model_no = isset($_GET['model_no']) ? trim((string) $_GET['model_no']) : '';
// Accept the mobile client's alias without changing canonical model_no precedence.
if ($model_no === '' && isset($_GET['model_id']) && is_scalar($_GET['model_id'])) {
    $model_no = trim((string) $_GET['model_id']);
}
$node_id = isset($_GET['node_id']) ? trim((string) $_GET['node_id']) : '';
// Optional SDUI optimization (ignored by older apps):
//   part=meta  -> shell + page list, no control trees
//   page_no=N  -> one page + its controls only
// Default (no part/page_no) remains the complete schema.
$part = isset($_GET['part']) ? trim((string) $_GET['part']) : '';
$page_no = isset($_GET['page_no']) ? trim((string) $_GET['page_no']) : '';
if ($page_no === '' && isset($_GET['pageNo'])) {
    $page_no = trim((string) $_GET['pageNo']);
}
$requestedModelNo = $model_no;
$requestedNodeId = $node_id;
$wantCompact = function_exists('efactor_schema_wants_compact') && efactor_schema_wants_compact();
$revisionOnly = function_exists('efactor_schema_is_revision_only') && efactor_schema_is_revision_only($part);
$deliveryMode = class_exists('\\App\\Services\\DeviceUiSchemaPageSlicer', false)
    ? \App\Services\DeviceUiSchemaPageSlicer::resolveMode($part, $page_no)
    : 'full';
if ($revisionOnly) {
    // Override slicer "full" when client asks for revision-only probe.
    $deliveryMode = 'revision';
}

if ($model_no === '') {
    echo json_encode([
        'status' => false,
        'message' => 'model_no is required',
    ]);
    exit();
}

$model_no_sql = $db->escape($model_no);

// Cheap metadata read first so a warm cache can skip ensure/normalize (same JSON shape).
$schemaMetaSql = "SELECT id, updated_at, node_id
        FROM device_ui_schemas
        WHERE model_name = '$model_no_sql'";
if ($node_id !== '') {
    $node_id_sql = $db->escape($node_id);
    $schemaMetaSql .= " AND node_id = '$node_id_sql'";
}
$schemaMetaSql .= ' ORDER BY updated_at DESC, id DESC LIMIT 1';
$schemaMeta = $db->get_row($schemaMetaSql);
if (!$schemaMeta && $requestedNodeId !== '') {
    $schemaMetaSql = "SELECT id, updated_at, node_id
            FROM device_ui_schemas
            WHERE model_name = '$model_no_sql'
            ORDER BY updated_at DESC, id DESC
            LIMIT 1";
    $schemaMeta = $db->get_row($schemaMetaSql);
}

$schemaUpdatedAtEarly = is_array($schemaMeta) && isset($schemaMeta['updated_at'])
    ? (string) $schemaMeta['updated_at']
    : '';

// Tiny revision-only probe — no ensure/normalize/full JSON (for future app short-circuit).
if ($revisionOnly) {
    $revision = function_exists('efactor_schema_revision')
        ? efactor_schema_revision($schemaUpdatedAtEarly)
        : 0;
    $revisionBody = json_encode([
        'status' => $revision > 0,
        'message' => $revision > 0 ? 'Schema revision' : 'Schema not found',
        'model_no' => $requestedModelNo,
        'node_id' => $requestedNodeId !== '' ? $requestedNodeId : null,
        'schemaRevision' => $revision,
        'revision' => $revision,
        'updated_at' => $schemaUpdatedAtEarly !== '' ? $schemaUpdatedAtEarly : null,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($revisionBody)) {
        $revisionBody = '{"status":false,"message":"Schema revision encode failed"}';
    }
    if (!headers_sent()) {
        header('X-Schema-Part: revision');
        if ($revision > 0) {
            header('ETag: "rev-' . $revision . '"');
        }
    }
    efactor_schema_emit_json_body($revisionBody);
    exit();
}

// Auto-create only when the row is missing. Full mapping sync on every GET made
// large models exceed the app's ~20s timeout (TimeoutException). Page-linking /
// API / Studio save paths already call autoPersist — do not rebuild on open.
$schemaEnsureState = array('attempted' => false, 'ok' => false, 'error' => '', 'detail' => null);
$schemaRowPresent = is_array($schemaMeta) && $schemaUpdatedAtEarly !== '';
if ($schemaRowPresent) {
    $schemaEnsureState = array(
        'attempted' => true,
        'ok' => true,
        'error' => '',
        'detail' => array('reason' => 'already_present'),
    );
} else {
    try {
        require_once __DIR__ . '/bootstrap_device_ui_schema.php';
        if (function_exists('efactor_ensure_device_ui_schema')) {
            efactor_ensure_device_ui_schema($model_no, $node_id);
        }
        if (function_exists('efactor_device_ui_schema_ensure_state')) {
            $schemaEnsureState = efactor_device_ui_schema_ensure_state();
        }
    } catch (Throwable $exception) {
        $schemaEnsureState['attempted'] = true;
        $schemaEnsureState['ok'] = false;
        $schemaEnsureState['error'] = $exception->getMessage();
        error_log('v8 auto schema sync failed: ' . $exception->getMessage());
    }
}

// Re-read meta after ensure so a just-created row is visible to cache + SELECT.
try {
    $schemaMetaAfterEnsure = $db->get_row($schemaMetaSql);
    if (!$schemaMetaAfterEnsure && $requestedNodeId !== '') {
        $schemaMetaSqlFallback = "SELECT id, updated_at, node_id
            FROM device_ui_schemas
            WHERE model_name = '$model_no_sql'
            ORDER BY updated_at DESC, id DESC
            LIMIT 1";
        $schemaMetaAfterEnsure = $db->get_row($schemaMetaSqlFallback);
    }
    if (is_array($schemaMetaAfterEnsure)) {
        $schemaMeta = $schemaMetaAfterEnsure;
        $schemaUpdatedAtEarly = isset($schemaMeta['updated_at'])
            ? (string) $schemaMeta['updated_at']
            : $schemaUpdatedAtEarly;
    }
} catch (Throwable $exception) {
    error_log('v8 schema meta refresh after ensure failed: ' . $exception->getMessage());
}

$schemaAppearanceMode = 'system';
try {
    $appearanceNormalizer = dirname(__DIR__) . '/app/services/DeviceUiSchemaNormalizer.php';
    if (!is_file($appearanceNormalizer)) {
        $appearanceNormalizer = dirname(__DIR__) . '/app/Services/DeviceUiSchemaNormalizer.php';
    }
    if (!class_exists('\\App\\Services\\DeviceUiSchemaNormalizer', false) && is_file($appearanceNormalizer)) {
        require_once $appearanceNormalizer;
    }
    $appearanceLibrary = dirname(__DIR__) . '/app/Libraries/AppAppearance.php';
    if (!class_exists('\\App\\Libraries\\AppAppearance', false) && is_file($appearanceLibrary)) {
        require_once $appearanceLibrary;
    }
    if (class_exists('\\App\\Services\\DeviceUiSchemaNormalizer', false) && class_exists('\\App\\Libraries\\AppAppearance', false)) {
        $appearanceUserId = \App\Services\DeviceUiSchemaNormalizer::resolveRequestUserId();
        if ($appearanceUserId > 0) {
            $schemaAppearanceMode = \App\Libraries\AppAppearance::resolve($appearanceUserId);
        }
    }
} catch (Throwable $exception) {
    $schemaAppearanceMode = 'system';
}
if ($schemaAppearanceMode !== 'light' && $schemaAppearanceMode !== 'dark' && $schemaAppearanceMode !== 'system') {
    $schemaAppearanceMode = 'system';
}

if ($schemaUpdatedAtEarly !== '') {
    $schemaMetaAfterSync = $db->get_row($schemaMetaSql);
    if (is_array($schemaMetaAfterSync) && isset($schemaMetaAfterSync['updated_at'])) {
        $schemaUpdatedAtEarly = (string) $schemaMetaAfterSync['updated_at'];
    }
}

$schemaCacheKey = '';
$cachedBody = null;
// Read and write must use this same list. A shorter write key never hit this lookup.
$efactorSchemaCacheParts = static function ($updatedAt) use (
    $requestedModelNo,
    $requestedNodeId,
    $deliveryMode,
    $part,
    $page_no,
    $wantCompact,
    $schemaAppearanceMode
) {
    return [
        'api_schema',
        $requestedModelNo,
        $requestedNodeId,
        $deliveryMode,
        $part,
        $page_no,
        $wantCompact ? 'compact-v1' : 'full',
        $updatedAt,
        'frame-index-v2',
        'legacy-contract-2026-11-27',
        'appearance-' . $schemaAppearanceMode,
        'page-slice-v1',
        'skip-live-nodes-v1',
    ];
};

if ($schemaUpdatedAtEarly !== '') {
    $schemaCacheKey = efactor_schema_cache_key($efactorSchemaCacheParts($schemaUpdatedAtEarly));
    // 10 minutes: layout rarely changes; a sync or Studio save bumps updated_at and misses cache.
    $cachedBody = efactor_schema_cache_get($schemaCacheKey, 600);
}

$body = false;
$schemaUpdatedAt = $schemaUpdatedAtEarly;
$servedFromCache = false;

if (is_string($cachedBody) && $cachedBody !== '') {
    $body = $cachedBody;
    $servedFromCache = true;
} else {

    $sql = "SELECT *
            FROM device_ui_schemas
            WHERE model_name = '$model_no_sql'";

    if ($node_id !== '') {
        $node_id_sql = $db->escape($node_id);
        $sql .= " AND node_id = '$node_id_sql'";
    }

    $sql .= ' ORDER BY updated_at DESC, id DESC LIMIT 1';
    $schema = $db->get_row($sql);

    // If the requested node_id is not stored on the row, still serve the latest model schema.
    if (!$schema && $requestedNodeId !== '') {
        $sql = "SELECT *
                FROM device_ui_schemas
                WHERE model_name = '$model_no_sql'
                ORDER BY updated_at DESC, id DESC
                LIMIT 1";
        $schema = $db->get_row($sql);
    }
}

if (!$servedFromCache && empty($schema)) {
    // Tell the caller why, so a missing schema can be traced to a model name or a
    // node that was never published instead of looking like a transport failure.
    $knownNodes = [];
    $knownModels = [];
    try {
        $rows = $db->get_results("SELECT DISTINCT node_id
                                  FROM device_ui_schemas
                                  WHERE model_name = '$model_no_sql'
                                  LIMIT 25");
        foreach ((array) $rows as $row) {
            $candidate = trim((string) ($row['node_id'] ?? ''));
            if ($candidate !== '') {
                $knownNodes[] = $candidate;
            }
        }

        $like = $db->escape('%' . $model_no . '%');
        $rows = $db->get_results("SELECT DISTINCT model_name
                                  FROM device_ui_schemas
                                  WHERE model_name LIKE '$like'
                                  LIMIT 25");
        foreach ((array) $rows as $row) {
            $candidate = trim((string) ($row['model_name'] ?? ''));
            if ($candidate !== '') {
                $knownModels[] = $candidate;
            }
        }
    } catch (Throwable $exception) {
        error_log('v8 schema diagnostics failed: ' . $exception->getMessage());
    }

    $ensureError = trim((string) ($schemaEnsureState['error'] ?? ''));
    $ensureDetail = isset($schemaEnsureState['detail']) && is_array($schemaEnsureState['detail'])
        ? $schemaEnsureState['detail']
        : null;
    if (!empty($schemaEnsureState['attempted']) && empty($schemaEnsureState['ok']) && $ensureError !== '') {
        $reason = 'Auto-generate could not persist a UI schema: ' . $ensureError
            . '. Link parameters (page linking) or open Design Studio once so a schema row can be created.';
    } elseif ($knownModels) {
        $reason = 'No published UI schema for this model_no. Link parameters or open Design Studio once so it can be generated automatically.';
    } else {
        $reason = 'model_no is not present in device_ui_schemas. Check the model name spelling used by the app, then link parameters or open Design Studio once.';
    }

    // Status stays 200: the shipped app treats a non-200 as a transport failure.
    echo json_encode([
        'status' => false,
        'message' => 'Schema not found',
        'reason' => $reason,
        'requested' => [
            'model_no' => $requestedModelNo,
            'node_id' => $requestedNodeId,
        ],
        'availableModels' => $knownModels,
        'availableNodes' => $knownNodes,
        'autoGenerate' => [
            'attempted' => !empty($schemaEnsureState['attempted']),
            'ok' => !empty($schemaEnsureState['ok']),
            'error' => $ensureError !== '' ? $ensureError : null,
            'detail' => $ensureDetail,
            'hint' => 'Warm GET never remaps existing rows. Missing rows are created once via autoPersist; Studio edits auto-save to device_ui_schemas.',
        ],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit();
}

$storedSchemaJson = '';
if (!$servedFromCache) {
    if (isset($schema['schema_json']) && is_string($schema['schema_json'])) {
        $storedSchemaJson = $schema['schema_json'];
        unset($schema['schema_json']);
    }

    $schemaUpdatedAt = isset($schema['updated_at']) ? (string) $schema['updated_at'] : $schemaUpdatedAt;
    if ($requestedNodeId !== '') {
        $schema['node_id'] = $requestedNodeId;
    }
}

$isSplitSchema = $storedSchemaJson !== ''
    && strpos($storedSchemaJson, '"schemaStorage"') !== false
    && strpos($storedSchemaJson, 'split-v1') !== false;
$serveStoredJson = !$servedFromCache && $storedSchemaJson !== '' && !$isSplitSchema && $deliveryMode === 'full';

/**
 * Build absolute api_schema.php URL for paging links.
 */
$efactor_schema_api_base = static function () {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (string) $_SERVER['SERVER_PORT'] === '443');
    $scheme = $https ? 'https' : 'http';
    $host = isset($_SERVER['HTTP_HOST']) ? (string) $_SERVER['HTTP_HOST'] : 'localhost';
    $script = isset($_SERVER['SCRIPT_NAME']) ? (string) $_SERVER['SCRIPT_NAME'] : '/v8/api_schema.php';
    if ($script === '' || $script[0] !== '/') {
        $script = '/v8/api_schema.php';
    }

    return $scheme . '://' . $host . $script;
};

/**
 * Normalize + optionally slice decoded schema_json, then wrap response body.
 *
 * @param array $row
 * @param array $decoded
 * @return array{body: string|false, ok: bool}
 */
$efactor_finalize_schema_response = static function (array $row, array $decoded) use (
    $requestedModelNo,
    $requestedNodeId,
    $deliveryMode,
    $part,
    $page_no,
    $schemaUpdatedAt,
    $efactor_schema_api_base,
    $wantCompact
) {
    $resolvedNodeId = $requestedNodeId !== ''
        ? $requestedNodeId
        : trim((string) ($row['node_id'] ?? ''));

    try {
        // Prefer lowercase services/ (repo path). Fall back to Services/ for hosts
        // that only have the PSR-4 capitalised folder — never load both.
        $normalizerCandidates = [
            dirname(__DIR__) . '/app/services/DeviceUiSchemaNormalizer.php',
            dirname(__DIR__) . '/app/Services/DeviceUiSchemaNormalizer.php',
        ];
        $normalizerFile = '';
        foreach ($normalizerCandidates as $candidate) {
            if (is_file($candidate)) {
                $normalizerFile = $candidate;
                break;
            }
        }
        if (!class_exists('\\App\\Services\\DeviceUiSchemaNormalizer', false) && $normalizerFile !== '') {
            // Avoid leaking compile warnings into the JSON body.
            $prevDisplay = ini_get('display_errors');
            $prevReporting = error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);
            ini_set('display_errors', '0');
            try {
                require_once $normalizerFile;
            } finally {
                if ($prevDisplay !== false) {
                    ini_set('display_errors', (string) $prevDisplay);
                }
                error_reporting($prevReporting);
            }
        }
        if (class_exists('\\App\\Services\\DeviceUiSchemaNormalizer', false)) {
            $schemaUserId = \App\Services\DeviceUiSchemaNormalizer::resolveRequestUserId();
            $decoded = \App\Services\DeviceUiSchemaNormalizer::normalize(
                $decoded,
                $requestedModelNo,
                $resolvedNodeId,
                $schemaUserId,
                ['skipLiveNodes' => true]
            );
        } else {
            error_log('v8 schema normalize skipped: DeviceUiSchemaNormalizer class not available'
                . ($normalizerFile !== '' ? (' at ' . $normalizerFile) : ''));
        }
    } catch (Throwable $exception) {
        error_log('v8 schema normalize failed: ' . $exception->getMessage());
    }

    if ($resolvedNodeId !== '') {
        $decoded['nodes'] = $resolvedNodeId;
        if (isset($decoded['state']) && is_array($decoded['state'])) {
            $decoded['state']['node_id'] = $resolvedNodeId;
        }
    }

    // Additive revision for app layout cache (numeric; app skips re-sync when ≤ cached).
    // Does not remove any fields — older clients ignore unknown keys.
    $revision = function_exists('efactor_schema_revision')
        ? efactor_schema_revision($schemaUpdatedAt)
        : 0;
    if ($revision <= 0) {
        $revision = (int) time();
    }
    $decoded['schemaRevision'] = $revision;
    $decoded['revision'] = $revision;
    if (!isset($decoded['meta']) || !is_array($decoded['meta'])) {
        $decoded['meta'] = [];
    }
    $decoded['meta']['schemaRevision'] = $revision;

    $paging = null;
    $message = 'Schema found';
    $activeMode = $deliveryMode;

    if ($activeMode !== 'full' && class_exists('\\App\\Services\\DeviceUiSchemaPageSlicer', false)) {
        $sliced = \App\Services\DeviceUiSchemaPageSlicer::apply(
            $decoded,
            $part !== '' ? $part : ($activeMode === 'page' ? 'page' : 'meta'),
            $page_no,
            [
                'model_no' => $requestedModelNo,
                'node_id' => $resolvedNodeId,
                'base_url' => $efactor_schema_api_base(),
                'updated_at' => $schemaUpdatedAt,
            ]
        );

        if (empty($sliced['ok'])) {
            $body = json_encode([
                'status' => false,
                'message' => $sliced['message'] ?? 'Page not found in schema',
                'error' => $sliced['error'] ?? 'PAGE_NOT_FOUND',
                'part' => $sliced['mode'] ?? $activeMode,
                'paging' => $sliced['paging'] ?? null,
                'requested' => [
                    'model_no' => $requestedModelNo,
                    'node_id' => $requestedNodeId,
                    'page_no' => $page_no,
                    'part' => $part,
                ],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            return ['body' => $body, 'ok' => false];
        }

        $decoded = $sliced['schema'];
        $paging = $sliced['paging'];
        $message = $sliced['message'] ?? $message;
        $activeMode = $sliced['mode'] ?? $activeMode;
    }

    // Phase B opt-in compact projection (default remains full for older apps).
    if ($wantCompact && function_exists('efactor_schema_apply_compact')) {
        $decoded = efactor_schema_apply_compact($decoded, $requestedModelNo, $resolvedNodeId);
        $message = 'Schema found (compact-v1)';
    }

    $row['schema_json'] = $decoded;
    $payload = [
        'status' => true,
        'message' => $message,
        // Same number as data.schema_json.schemaRevision. Top-level so the app
        // can compare layout version without walking the control tree.
        'schemaRevision' => $revision,
        'revision' => $revision,
        'data' => $row,
    ];
    // Envelope-only fields for optimized clients. Older apps ignore unknown keys.
    // schemaRevision / revision are always present. part and paging are added
    // only for part=meta and page_no requests. A request with neither still
    // returns the complete schema_json.
    if ($activeMode !== 'full') {
        $payload['part'] = $activeMode;
        if (is_array($paging)) {
            $payload['paging'] = $paging;
        }
    }
    if ($wantCompact) {
        $payload['projection'] = 'compact-v1';
    }

    $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    unset($decoded, $row, $paging);

    return ['body' => $body, 'ok' => true];
};

if (!$servedFromCache) {
    $body = false;

    if ($serveStoredJson) {
        // Fast path used to splice raw schema_json. Still normalize so contract
        // fixes (send icon, sendButton, empty props {}, ParameterCard children)
        // reach the app without requiring a republish.
        $decodedFast = null;
        if (class_exists('\\App\\Services\\DeviceUiSchemaGenerator', false)) {
            $decodedFast = \App\Services\DeviceUiSchemaGenerator::decode($storedSchemaJson);
        } else {
            $decodedFast = json_decode($storedSchemaJson, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decodedFast)) {
                $decodedFast = null;
            }
        }

        if (is_array($decodedFast)) {
            $finalized = $efactor_finalize_schema_response($schema, $decodedFast);
            $body = $finalized['body'];
            unset($decodedFast, $storedSchemaJson, $schema);
        } else {
            $rowJson = json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($rowJson !== false && substr($rowJson, -1) === '}') {
                $body = '{"status":true,"message":"Schema found","data":'
                    . substr($rowJson, 0, -1)
                    . ',"schema_json":' . $storedSchemaJson
                    . '}}';
                unset($storedSchemaJson, $rowJson, $schema);
            } else {
                unset($rowJson);
                $body = false;
            }
        }
    } else {
        $decoded = null;
        if ($storedSchemaJson !== '' && class_exists('\\App\\Services\\DeviceUiSchemaGenerator', false)) {
            $decoded = \App\Services\DeviceUiSchemaGenerator::decode($storedSchemaJson);
        } elseif ($storedSchemaJson !== '') {
            $decoded = json_decode($storedSchemaJson, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                $decoded = null;
            }
        }
        unset($storedSchemaJson);

        if (is_array($decoded)) {
            $finalized = $efactor_finalize_schema_response($schema, $decoded);
            $body = $finalized['body'];
            unset($decoded, $schema);
        } else {
            $body = json_encode([
                'status' => true,
                'message' => 'Schema found',
                'data' => $schema,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            unset($schema);
        }
    }

    if ($body === false) {
        echo json_encode([
            'status' => false,
            'message' => 'Schema encode failed',
        ]);
        exit();
    }

    // Refresh cache key if ensure/sync bumped updated_at.
    if ($schemaUpdatedAt !== '') {
        $schemaCacheKey = efactor_schema_cache_key($efactorSchemaCacheParts($schemaUpdatedAt));
        efactor_schema_cache_set($schemaCacheKey, $body);
    }
}

// ETag must be stable for identical schema content. Every request re-stamps
// generation/sync times (normalizedAt, generatedAt, generatedAtIso, updatedAt,
// mappingSyncedAt, row updated_at, connectivity timestamp) even when nothing
// else changed, so hashing the raw body produced a new ETag each call and 304
// never matched. Hash with only those timestamp values blanked; the body sent
// is unchanged, and any real schema change still alters the hash.
$etagSource = preg_replace(
    [
        '/"(normalizedAt|generatedAt|generatedAtIso|updatedAt|updated_at|mappingSyncedAt)":"[^"]*"/',
        '/"timestamp":\d+/',
    ],
    [
        '"$1":""',
        '"timestamp":0',
    ],
    $body
);
if (!is_string($etagSource)) {
    $etagSource = $body;
}
$etag = '"' . substr(hash('sha256', $etagSource), 0, 32) . '"';
unset($etagSource);
// ETag is the hash of this response body, so page_no=1 and page_no=2 differ.
// A later request for the same page with If-None-Match returns 304.
header('ETag: ' . $etag);
$schemaRevisionHeader = function_exists('efactor_schema_revision')
    ? (int) efactor_schema_revision($schemaUpdatedAt)
    : 0;
if ($schemaRevisionHeader > 0) {
    header('X-Schema-Revision: ' . $schemaRevisionHeader);
}
if ($deliveryMode !== 'full' && $deliveryMode !== '') {
    header('X-Schema-Part: ' . $deliveryMode);
}
if ($schemaUpdatedAt !== '') {
    $modified = strtotime($schemaUpdatedAt);
    if ($modified) {
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $modified) . ' GMT');
    }
}

$ifNoneMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
if ($ifNoneMatch !== '') {
    foreach (explode(',', $ifNoneMatch) as $candidate) {
        $candidate = trim($candidate);
        if (stripos($candidate, 'W/') === 0) {
            $candidate = trim(substr($candidate, 2));
        }
        // Apache mod_deflate/mod_brotli append -gzip/-br to the ETag it forwards;
        // clients echo that suffixed value back, so accept it as the same tag.
        $candidate = trim((string) $candidate, '"');
        $candidate = preg_replace('/-(gzip|br|deflate)$/', '', $candidate);
        if ($candidate === trim($etag, '"') || $candidate === '*') {
            http_response_code(304);
            exit();
        }
    }
}

if (!headers_sent()) {
    header('X-Schema-Cache: ' . ($servedFromCache ? 'HIT' : 'MISS'));
    header('X-Schema-Projection: ' . ($wantCompact ? 'compact-v1' : 'full'));
}
efactor_schema_emit_json_body($body);
exit();
