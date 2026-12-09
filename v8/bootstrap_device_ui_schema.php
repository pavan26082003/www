<?php

/**
 * Creates or refreshes the device UI schema for a model when the mobile API is
 * called. Missing rows are generated; existing rows are synced from current
 * pages/APIs/page-linking without requiring Design Studio "Save Changes".
 * Pages and controls come from the model, not the logged-in profile.
 * An empty model still gets one shell page.
 *
 * Production Linux is case-sensitive: the model file is often
 * app/Models/view_page_model.php while the class is View_page_model. PSR-4
 * autoload alone fails there — Studio paths already require both casings;
 * this bootstrap must do the same or api_schema never auto-persists.
 */

function efactor_device_ui_schema_ensure_state($set = null)
{
    static $state = array(
        'attempted' => false,
        'ok' => false,
        'error' => '',
        'detail' => null,
    );
    if (is_array($set)) {
        $state = array_merge($state, $set);
    }

    return $state;
}

/**
 * Boot CodeIgniter (if needed) and load View_page_model with case-safe requires.
 *
 * @return array{ok:bool,error:string,model:?\App\Models\View_page_model}
 */
function efactor_load_view_page_model_for_schema()
{
    @ini_set('memory_limit', '2048M');

    // CodeIgniter App config reads HTTP_HOST during boot. Standalone / CLI /
    // some reverse-proxy calls can omit it and cascade into fatal errors.
    if (empty($_SERVER['HTTP_HOST'])) {
        $fallbackHost = 'localhost';
        if (!empty($_SERVER['SERVER_NAME'])) {
            $fallbackHost = (string) $_SERVER['SERVER_NAME'];
        }
        $_SERVER['HTTP_HOST'] = $fallbackHost;
    }
    if (empty($_SERVER['SCRIPT_NAME'])) {
        $_SERVER['SCRIPT_NAME'] = '/index.php';
    }
    if (!isset($_SERVER['REQUEST_URI'])) {
        $_SERVER['REQUEST_URI'] = '/';
    }
    if (empty($_SERVER['DOCUMENT_ROOT'])) {
        $_SERVER['DOCUMENT_ROOT'] = str_replace('\\', '/', dirname(__DIR__));
    }

    $bootstrapCandidates = array(
        __DIR__ . '/../app/Libraries/AppHomeBootstrap.php',
        dirname(__DIR__) . '/app/Libraries/AppHomeBootstrap.php',
    );
    $docRoot = rtrim(str_replace('\\', '/', (string) ($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
    if ($docRoot !== '') {
        $bootstrapCandidates[] = $docRoot . '/app/Libraries/AppHomeBootstrap.php';
        // Common prod layout: docroot is /public, app sits next to it.
        $bootstrapCandidates[] = dirname($docRoot) . '/app/Libraries/AppHomeBootstrap.php';
    }

    $bootstrapped = false;
    $bootError = '';
    foreach (array_unique($bootstrapCandidates) as $path) {
        if (!is_file($path)) {
            continue;
        }
        require_once $path;
        if (!class_exists(\App\Libraries\AppHomeBootstrap::class, false)) {
            continue;
        }
        try {
            \App\Libraries\AppHomeBootstrap::bootIfNeeded();
            $bootstrapped = true;
            break;
        } catch (Throwable $exception) {
            $bootError = $exception->getMessage();
            error_log('Device UI schema bootstrap failed: ' . $bootError);
        }
    }

    if (!$bootstrapped) {
        return array(
            'ok' => false,
            'error' => $bootError !== ''
                ? ('CI boot failed: ' . $bootError)
                : 'CI boot or AppHomeBootstrap missing',
            'model' => null,
        );
    }

    // Linux-safe load: class View_page_model, file may be view_page_model.php.
    if (!class_exists(\App\Models\View_page_model::class, false)) {
        $modelDirs = array();
        if (defined('APPPATH')) {
            $modelDirs[] = rtrim(str_replace('\\', '/', APPPATH), '/') . '/Models';
        }
        $modelDirs[] = str_replace('\\', '/', dirname(__DIR__)) . '/app/Models';
        $modelDirs[] = str_replace('\\', '/', __DIR__) . '/../app/Models';
        if ($docRoot !== '') {
            $modelDirs[] = $docRoot . '/app/Models';
            $modelDirs[] = dirname($docRoot) . '/app/Models';
        }

        foreach (array_unique($modelDirs) as $dir) {
            foreach (array('View_page_model.php', 'view_page_model.php') as $fileName) {
                $modelFile = $dir . '/' . $fileName;
                if (!is_file($modelFile)) {
                    continue;
                }
                require_once $modelFile;
                break 2;
            }
        }
    }

    // Also pull View_page_ui_model's parent require path (same case fallback).
    if (!class_exists(\App\Models\View_page_model::class, false)) {
        $uiDirs = array();
        if (defined('APPPATH')) {
            $uiDirs[] = rtrim(str_replace('\\', '/', APPPATH), '/') . '/Models';
        }
        $uiDirs[] = str_replace('\\', '/', dirname(__DIR__)) . '/app/Models';
        foreach (array_unique($uiDirs) as $dir) {
            foreach (array('View_page_ui_model.php', 'view_page_ui_model.php') as $fileName) {
                $uiFile = $dir . '/' . $fileName;
                if (!is_file($uiFile)) {
                    continue;
                }
                require_once $uiFile;
                break 2;
            }
        }
    }

    if (!class_exists(\App\Models\View_page_model::class, false)
        && !class_exists(\App\Models\View_page_model::class, true)) {
        return array(
            'ok' => false,
            'error' => 'View_page_model missing (autoload/case). Expected app/Models/view_page_model.php',
            'model' => null,
        );
    }

    try {
        $model = new \App\Models\View_page_model();
    } catch (Throwable $exception) {
        return array(
            'ok' => false,
            'error' => 'View_page_model construct failed: ' . $exception->getMessage(),
            'model' => null,
        );
    }

    return array(
        'ok' => true,
        'error' => '',
        'model' => $model,
    );
}

function efactor_ensure_device_ui_schema($modelno, $nodeId = '')
{
    $modelno = trim((string) $modelno);
    $nodeId = trim((string) $nodeId);
    efactor_device_ui_schema_ensure_state(array(
        'attempted' => true,
        'ok' => false,
        'error' => '',
        'detail' => null,
    ));

    if ($modelno === '') {
        efactor_device_ui_schema_ensure_state(array('error' => 'empty_model'));
        return false;
    }

    // First-time create can be heavy; give the request room before the app's ~20s client timeout.
    if (function_exists('set_time_limit')) {
        @set_time_limit(90);
    }
    @ini_set('max_execution_time', '90');

    $loaded = efactor_load_view_page_model_for_schema();
    if (empty($loaded['ok']) || empty($loaded['model'])) {
        $error = (string) ($loaded['error'] ?? 'View_page_model unavailable');
        efactor_device_ui_schema_ensure_state(array('error' => $error));
        error_log('Device UI schema auto-generate unavailable for ' . $modelno . ': ' . $error);
        return false;
    }

    /** @var \App\Models\View_page_model $model */
    $model = $loaded['model'];

    try {
        // Hot path: row already stored → do not sync/rebuild (avoids app 20s timeouts).
        if (method_exists($model, 'hasPersistedDeviceUiSchema')
            && $model->hasPersistedDeviceUiSchema($modelno, $nodeId)) {
            efactor_device_ui_schema_ensure_state(array(
                'ok' => true,
                'error' => '',
                'detail' => array('reason' => 'already_present'),
            ));
            return true;
        }

        // Missing row only: create + verify persisted row.
        if (method_exists($model, 'autoPersistDeviceUiSchema')) {
            $result = $model->autoPersistDeviceUiSchema($modelno, $nodeId);
            efactor_device_ui_schema_ensure_state(array('detail' => $result));
            if (!empty($result['saved']) || !empty($result['synced']) || !empty($result['created'])) {
                // Confirm the row is readable — soft success flags alone are not enough.
                $persistedOk = method_exists($model, 'hasPersistedDeviceUiSchema')
                    ? $model->hasPersistedDeviceUiSchema($modelno, $nodeId)
                    : true;
                if ($persistedOk) {
                    efactor_device_ui_schema_ensure_state(array('ok' => true, 'error' => ''));
                    return true;
                }
            }
            $persistError = trim((string) ($result['error'] ?? $result['reason'] ?? ''));
            if ($persistError === '' && method_exists($model, 'getDeviceUiSaveError')) {
                $persistError = trim((string) $model->getDeviceUiSaveError());
            }
            if ($persistError === '') {
                $persistError = 'persist_failed';
            }
            efactor_device_ui_schema_ensure_state(array('error' => $persistError));
            error_log('Device UI schema autoPersist soft-fail for ' . $modelno . ': ' . $persistError);
        }

        if (method_exists($model, 'ensureDeviceUiSchema')) {
            $schema = $model->ensureDeviceUiSchema($modelno, $nodeId, true);
            if (is_array($schema) && !empty($schema['schemaType'])) {
                // Cheap row check only — getDeviceUiSchema would sync+normalize again.
                $persistedOk = method_exists($model, 'hasPersistedDeviceUiSchema')
                    ? $model->hasPersistedDeviceUiSchema($modelno, $nodeId)
                    : true;
                if ($persistedOk) {
                    efactor_device_ui_schema_ensure_state(array(
                        'ok' => true,
                        'error' => '',
                        'detail' => array('reason' => 'ensured'),
                    ));
                    return true;
                }
            }

            $saveError = method_exists($model, 'getDeviceUiSaveError')
                ? trim((string) $model->getDeviceUiSaveError())
                : '';
            efactor_device_ui_schema_ensure_state(array(
                'error' => $saveError !== '' ? $saveError : 'ensure_produced_no_row',
            ));
            error_log('Device UI schema auto-generate produced no persisted row for ' . $modelno
                . ($saveError !== '' ? (': ' . $saveError) : ''));

            return false;
        }

        efactor_device_ui_schema_ensure_state(array('error' => 'ensureDeviceUiSchema missing'));
        error_log('Device UI schema auto-generate produced no persisted row for ' . $modelno);

        return false;
    } catch (Throwable $exception) {
        $message = $exception->getMessage();
        efactor_device_ui_schema_ensure_state(array('error' => $message));
        error_log('Device UI schema auto-generate failed for ' . $modelno . ': ' . $message);

        return false;
    }
}

/**
 * One-shot backfill for existing models missing device_ui_schemas rows.
 */
function efactor_backfill_missing_device_ui_schemas($limit = 100)
{
    $loaded = efactor_load_view_page_model_for_schema();
    if (empty($loaded['ok']) || empty($loaded['model'])) {
        return array(
            'processed' => 0,
            'saved' => 0,
            'failed' => 0,
            'models' => array(),
            'error' => (string) ($loaded['error'] ?? 'View_page_model missing'),
        );
    }

    try {
        $model = $loaded['model'];
        if (method_exists($model, 'backfillMissingDeviceUiSchemas')) {
            return $model->backfillMissingDeviceUiSchemas($limit);
        }
    } catch (Throwable $exception) {
        error_log('Device UI schema backfill failed: ' . $exception->getMessage());
        return array(
            'processed' => 0,
            'saved' => 0,
            'failed' => 0,
            'models' => array(),
            'error' => $exception->getMessage(),
        );
    }

    return array('processed' => 0, 'saved' => 0, 'failed' => 0, 'models' => array());
}
