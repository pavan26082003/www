<?php

namespace App\Libraries;

/**
 * Normalizes efactorproduct rows into IoT SDUI device payloads.
 */
class IotDeviceNormalizer
{
    public static function deviceFieldCatalog(): array
    {
        return array(
            'identity' => array(
                'product_id' => 'Unique efactorproduct row id (primary list key)',
                'id'         => 'Same as product_id — stable device list id',
                'node_id'    => 'Hardware node id — use for control APIs (power, card click)',
                'user_id'    => 'Owner user id',
            ),
            'model' => array(
                'model_id'     => 'Model identifier (model_number, else model_name)',
                'model_no'     => 'Model number alias used by mobile apps (same as model_number)',
                'modelName'    => 'Model display name from DB model_name',
                'modelNumber'  => 'Model number from DB model_number',
                'model_name'   => 'Snake_case alias of modelName',
                'model_number' => 'Snake_case alias of modelNumber',
                'moduleType'   => 'Connectivity module e.g. WIFI',
            ),
            'node' => array(
                'node.node_id'     => 'Hardware node id',
                'node.gateway_id'  => 'Gateway id (add_gateway)',
                'node.module_type' => 'Module type',
                'node.is_added'    => 'Whether device is added to gateway',
            ),
            'product' => array(
                'product_name' => 'User-facing product/display name',
                'productName'  => 'Device type label from device_type column',
                'device_type'  => 'Device type string',
                'devicetype'   => 'Alias of device_type',
                'name'         => 'Alias of product_name',
                'prod_category'=> 'Product category string',
                'category_id'  => 'Category id',
                'product_category_name' => 'Resolved category name',
            ),
            'brand' => array(
                'brand_name' => 'Brand name',
                'brandName'  => 'Alias of brand_name',
                'brandLogo'  => 'Brand logo URL',
                'brand_logo' => 'Alias of brandLogo',
                'vendor_id'  => 'Vendor/brand id',
                'vendor_name'=> 'Vendor name from DB',
            ),
            'media' => array(
                'productImage'  => 'Model image URL from vendorproducts.model_logo in files/model_logo. Category image is used only when the model has no logo.',
                'product_image' => 'Alias of productImage',
            ),
            'status' => array(
                'online'  => 'Boolean online state',
                'power'   => 'Boolean power on state',
                'status'  => 'Online or Offline label',
            ),
            'icons' => array(
                'resolvedIconId'  => 'Matched icon id from icons.catalog',
                'resolvedIcon'    => 'Full icon spec object',
                'resolvedIconSvg' => 'Inline SVG markup for fallback',
            ),
            'actions' => array(
                'actions.onCardClick'   => 'POST device_card_click with node_id',
                'actions.onPowerToggle' => 'POST device_power_toggle with node_id',
                'actions.onCardClick.navigate' => 'Set only when is_dual is true. type dualDevices, with node_id (and dual_model_id for vendor duals, dual_peer_node_id for hardware pairs).',
            ),
            'dual' => array(
                'is_dual'          => 'True for hardware dual_mode pairs or vendor dual products',
                'model_type'       => 'dual or normal',
                'dual_mode'        => 'Raw efactorproduct.dual_mode (enable when hardware dual)',
                'dual_id'          => 'Peer node_id from efactorproduct.dual_id',
                'dual_peer_node_id'=> 'Resolved peer node_id for hardware pairs',
                'dual_pair_source' => 'hardware or vendor',
                'dual_model_id'    => 'vendorproducts id of the dual model. 0 for hardware pairs / normal devices',
                'dual_components'  => 'Paired models/devices ordered by slot_no',
                'dual_components[].id' => 'Component / vendorproduct id',
                'dual_components[].slot_no' => 'Display order (1, 2, …)',
                'dual_components[].slot_label' => 'Short slot label e.g. Model 1 / Model 2',
                'dual_components[].description' => 'Unique card title for selection screen (may include slot + short node suffix when models match)',
                'dual_components[].node_id' => 'Peer hardware node_id for this model',
                'dual_components[].model_name' => 'Model display name',
                'dual_components[].model_number' => 'Model number used to open device UI (preferred)',
                'dual_components[].online' => 'Boolean live online state for this peer node',
                'dual_components[].status' => 'Online or Offline label for card status text',
                'dual_components[].power' => 'Boolean power state for this peer node',
                'dual_components[].brand' => 'Brand label',
                'dual_components[].model_logo' => 'Optional image path/url',
                'dual_components[].ui_path' => 'Optional web-only helper path. Native app should open by model_number + node_id instead',
            ),
        );
    }

    /**
     * Normalize a raw DB row into a full device object.
     */
    public static function fromRow(array $row, string $apiBaseUrl = ''): array
    {
        $online      = self::isOnline($row['internet'] ?? null);
        $power       = self::isPowerOn($row['power'] ?? null);
        $productType = self::cleanText($row['device_type'] ?? '');
        $modelName   = self::cleanText($row['model_name'] ?? '');
        $displayName = self::displayName(self::cleanText($row['name'] ?? ''), $productType, $modelName);
        $brandName   = self::cleanText($row['brand_name'] ?? $row['vendor_name'] ?? $row['vendor_type'] ?? '');
        $brandLogo   = trim((string) ($row['brand_logo'] ?? $row['device_brand_logo'] ?? ''));
        if ($brandLogo === '') {
            $brandLogo = self::probeBrandLogoFile($brandName);
        }
        $modelNumber = self::cleanText($row['model_number'] ?? '');
        $modelId     = $modelNumber !== '' ? $modelNumber : $modelName;
        $productId   = (string) ($row['id'] ?? '');
        $nodeId      = self::cleanText($row['node_id'] ?? '');
        $gatewayId   = self::sanitizeDbValue($row['add_gateway'] ?? '');
        $moduleType  = self::sanitizeDbValue($row['module_type'] ?? '');
        $isAdded     = self::sanitizeDbValue($row['is_added'] ?? '');
        $accessToken = self::sanitizeDbValue($row['access_token'] ?? '');

        $device = array(
            'product_id' => $productId,
            'id'         => $productId !== '' ? $productId : ($nodeId !== '' ? $nodeId : 'device-' . uniqid()),
            'user_id'      => isset($row['user_id']) ? (int) $row['user_id'] : null,
            'node_id'      => $nodeId,
            'access_token' => $accessToken,

            'vendor_name'  => self::cleanText($row['vendor_name'] ?? ''),
            'vendor_id'    => self::sanitizeDbValue($row['vendor_id'] ?? ''),
            'category_id'  => self::sanitizeDbValue($row['category_id'] ?? ''),
            'prod_category'=> self::cleanText($row['prod_category'] ?? ''),
            'product_category_name' => self::cleanText($row['product_category_name'] ?? ''),

            'devicetype'   => $productType !== '' ? $productType : 'Device',
            'device_type'  => $productType !== '' ? $productType : 'Device',
            'productName'  => $productType !== '' ? $productType : 'Device',
            'product_name' => $displayName !== '' ? $displayName : ($productType !== '' ? $productType : 'Device'),
            'name'         => $displayName !== '' ? $displayName : ($productType !== '' ? $productType : 'Device'),

            'brandName'    => $brandName !== '' ? $brandName : 'Efactor',
            'brand_name'   => $brandName !== '' ? $brandName : 'Efactor',
            'brandLogo'    => self::assetUrl($brandLogo),
            'brand_logo'   => self::assetUrl($brandLogo),

            'productImage' => self::assetUrl($row['product_image'] ?? ''),
            'product_image'=> self::assetUrl($row['product_image'] ?? ''),

            'status'       => $online ? 'Online' : 'Offline',
            'online'       => $online,
            'power'        => $power,
            'powerOn'      => $power,

            'model_id'     => $modelId,
            'model_no'     => $modelNumber,
            'modelName'    => $modelName,
            'modelNumber'  => $modelNumber,
            'model_name'   => $modelName,
            'model_number' => $modelNumber,
            'moduleType'   => $moduleType,
            'gatewayId'    => $gatewayId,
            'isAdded'      => $isAdded,

            'dual_mode'    => self::sanitizeDbValue($row['dual_mode'] ?? ''),
            'dual_id'      => self::sanitizeDbValue($row['dual_id'] ?? ''),
            'dual_peer_node_id' => self::sanitizeDbValue($row['dual_id'] ?? ''),

            'node' => array(
                'node_id'     => $nodeId,
                'gateway_id'  => $gatewayId,
                'module_type' => $moduleType,
                'is_added'    => $isAdded,
            ),
        );

        return self::attachActions($device, $apiBaseUrl);
    }

    /**
     * Ensure an already-built device array has all canonical keys and node block.
     */
    public static function finalize(array $device, string $apiBaseUrl = ''): array
    {
        if (isset($device['id']) && !isset($device['product_id'])) {
            $device['product_id'] = (string) $device['id'];
        }
        if (isset($device['product_id']) && empty($device['id'])) {
            $device['id'] = (string) $device['product_id'];
        }

        $modelNumber = self::cleanText($device['modelNumber'] ?? $device['model_number'] ?? '');
        $modelName   = self::cleanText($device['modelName'] ?? $device['model_name'] ?? '');
        if (empty($device['model_id'])) {
            $device['model_id'] = $modelNumber !== '' ? $modelNumber : $modelName;
        }
        if (empty($device['model_name'])) {
            $device['model_name'] = $modelName;
        }
        if (empty($device['model_number'])) {
            $device['model_number'] = $modelNumber;
        }
        if (empty($device['model_no'])) {
            $device['model_no'] = $modelNumber !== '' ? $modelNumber : $modelName;
        }
        if (empty($device['modelNumber'])) {
            $device['modelNumber'] = $modelNumber;
        }

        $nodeId = self::cleanText($device['node_id'] ?? '');
        $gatewayId = self::sanitizeDbValue($device['gatewayId'] ?? $device['gateway_id'] ?? '');
        $moduleType = self::sanitizeDbValue($device['moduleType'] ?? $device['module_type'] ?? '');
        $isAdded = self::sanitizeDbValue($device['isAdded'] ?? $device['is_added'] ?? '');

        $device['node_id'] = $nodeId;
        $device['gatewayId'] = $gatewayId;
        $device['isAdded'] = $isAdded;
        $device['moduleType'] = $moduleType;
        $device['access_token'] = self::sanitizeDbValue($device['access_token'] ?? '');
        // Preserve hardware dual flags through hydrate/finalize (do not drop them).
        if (!isset($device['dual_mode'])) {
            $device['dual_mode'] = '';
        } else {
            $device['dual_mode'] = self::sanitizeDbValue($device['dual_mode']);
        }
        if (!isset($device['dual_id'])) {
            $device['dual_id'] = '';
        } else {
            $device['dual_id'] = self::sanitizeDbValue($device['dual_id']);
        }
        if (trim((string) ($device['dual_peer_node_id'] ?? '')) === '' && $device['dual_id'] !== '') {
            $device['dual_peer_node_id'] = $device['dual_id'];
        }
        $device['node'] = array(
            'node_id'     => $nodeId,
            'gateway_id'  => $gatewayId,
            'module_type' => $moduleType,
            'is_added'    => $isAdded,
        );

        $online = array_key_exists('online', $device)
            ? self::isOnline($device['online'])
            : self::isOnline($device['internet'] ?? ($device['status'] ?? null));
        $power = self::isPowerOn($device['power'] ?? null);

        $device['online'] = $online;
        $device['power'] = $power;
        $device['powerOn'] = $power;
        $device['status'] = $online ? 'Online' : 'Offline';

        return self::attachActions($device, $apiBaseUrl);
    }

    public static function uniqueRows(array $rows): array
    {
        $seen   = array();
        $unique = array();
        foreach ($rows as $row) {
            $key = (string) ($row['id'] ?? ('row-' . count($unique)));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $unique[]   = $row;
        }

        return $unique;
    }

    private static function attachActions(array $device, string $apiBaseUrl): array
    {
        $base = rtrim($apiBaseUrl !== '' ? $apiBaseUrl : self::detectApiBaseUrl(), '/');
        $nodeId = (string) ($device['node_id'] ?? '');

        $existingNavigate = $device['actions']['onCardClick']['navigate'] ?? null;
        $device['actions'] = array(
            'onCardClick' => array(
                'method' => 'POST',
                'url'    => $base . '?action=device_card_click',
                'body'   => array('node_id' => $nodeId),
            ),
            'onPowerToggle' => array(
                'method' => 'POST',
                'url'    => $base . '?action=device_power_toggle',
                'headers' => array(
                    'Content-Type'       => 'application/json',
                    'X-IOT-Access-Token' => '{{auth.access_token}}',
                ),
                'body'   => array(
                    'node_id' => $nodeId,
                    'command' => '{{toggle_next|off:on}}',
                    'power'   => '{{toggle_next}}',
                ),
                'enabledWhen' => '{{device.online == true && device.node_id != ""}}',
                // Live telemetry only after toggle — catalog refresh is for add/remove/membership.
                'refreshAfter' => array('getAllNodesStatus'),
                'responsePowerField' => 'power',
            ),
        );
        if (is_array($existingNavigate) && $existingNavigate !== array()) {
            $device['actions']['onCardClick']['navigate'] = $existingNavigate;
        }

        return $device;
    }

    public static function isOnline($value): bool
    {
        return in_array(strtolower(trim(self::plainString($value))), array('1', 'true', 'yes', 'online', 'connected'), true);
    }

    public static function isPowerOn($value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value === 1;
        }

        $normalized = strtolower(trim(self::plainString($value)));
        if ($normalized === '' || in_array($normalized, array('0', '00', 'false', 'no', 'off', 'null', 'undefined'), true)) {
            return false;
        }

        return in_array($normalized, array('1', '01', 'true', 'yes', 'on'), true);
    }

    private static function sanitizeDbValue($value): string
    {
        $value = trim(self::plainString($value));
        if ($value === '' || strtoupper($value) === 'NULL') {
            return '';
        }

        return $value;
    }

    /**
     * Use the model name when the stored name is only the device type.
     * A distinct name, such as a room label, stays as the card title.
     */
    private static function displayName(string $name, string $type, string $modelName): string
    {
        $generic = $name === ''
            || strcasecmp($name, 'device') === 0
            || ($type !== '' && strcasecmp($name, $type) === 0);
        if ($generic && $modelName !== '' && strcasecmp($modelName, 'device') !== 0) {
            return $modelName;
        }
        if ($name !== '') {
            return $name;
        }
        if ($type !== '') {
            return $type;
        }

        return 'Device';
    }

    private static function cleanText($value): string
    {
        $value = self::plainString($value);
        if ($value === '') {
            return '';
        }
        $value = html_entity_decode($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $value = strip_tags($value);
        $value = str_replace(array(chr(34) . '>', chr(39) . '>', '>'), ' ', $value);
        $value = preg_replace('/\s+/', ' ', $value);
        $value = trim(self::plainString($value));
        if (strtoupper($value) === 'NULL') {
            return '';
        }

        return $value;
    }

    /**
     * Device names from the field can contain invalid UTF-8.
     * html_entity_decode throws on those bytes and get_iot_schema then returns HTTP 500.
     *
     * @param mixed $value
     */
    public static function plainString($value): string
    {
        if (is_bool($value) || is_int($value) || is_float($value)) {
            if (is_float($value) && !is_finite($value)) {
                return '';
            }
            $value = (string) $value;
        } elseif (!is_string($value)) {
            return '';
        }

        if (function_exists('mb_convert_encoding')) {
            $clean = @mb_convert_encoding($value, 'UTF-8', 'UTF-8');
            if (is_string($clean)) {
                $value = $clean;
            }
        } elseif (function_exists('iconv')) {
            $clean = @iconv('UTF-8', 'UTF-8//IGNORE', $value);
            if (is_string($clean)) {
                $value = $clean;
            }
        }

        return $value;
    }

    public static function assetUrl(?string $path): string
    {
        $path = trim((string) $path);
        if ($path === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $path)) {
            return self::preferHttps($path);
        }

        $host = $_SERVER['HTTP_HOST'] ?? '';
        $scheme = self::publicScheme($host);
        if (strpos($path, '/') !== false) {
            return $host ? self::preferHttps($scheme . '://' . $host . '/' . ltrim($path, '/')) : '/' . ltrim($path, '/');
        }

        $url = $host ? $scheme . '://' . $host . '/files/brand_logo/' . rawurlencode($path) : '/files/brand_logo/' . rawurlencode($path);

        return self::preferHttps($url);
    }

    private static function publicScheme(string $host): string
    {
        $hostName = strtolower((string) preg_replace('/:\d+$/', '', $host));
        if (preg_match('/(^|\.)efactor\.tech$/', $hostName)) {
            return 'https';
        }
        $forwarded = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        if ($forwarded === 'https' || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')) {
            return 'https';
        }

        return 'http';
    }

    private static function preferHttps(string $url): string
    {
        $url = trim($url);
        if ($url === '' || stripos($url, 'http://') !== 0) {
            return $url;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        // Android/iOS block cleartext http for logos/avatars/QR — upgrade all non-local hosts.
        if ($host === '' || in_array($host, array('localhost', '127.0.0.1', '::1'), true)) {
            return $url;
        }

        return 'https://' . substr($url, 7);
    }

    /**
     * Last resort when the brand row has no logo column: use a file already
     * stored under files/brand_logo for that brand name.
     */
    private static function probeBrandLogoFile(string $brandName): string
    {
        $brandName = trim($brandName);
        if ($brandName === '') {
            return '';
        }
        $root = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\');
        if ($root === '') {
            return '';
        }
        $slug = strtolower((string) preg_replace('/[^a-z0-9]+/i', '', $brandName));
        $names = array_values(array_unique(array_filter(array(
            $slug,
            strtolower(str_replace(' ', '', $brandName)),
        ))));
        $dirs = array('brand_logo', 'brand_logo_dark');
        $exts = array('png', 'jpg', 'jpeg', 'webp');
        foreach ($dirs as $dir) {
            foreach ($names as $name) {
                if ($name === '') {
                    continue;
                }
                foreach ($exts as $ext) {
                    $relative = 'files/' . $dir . '/' . $name . '.' . $ext;
                    $absolute = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                    if (is_file($absolute)) {
                        return $relative;
                    }
                }
            }
        }

        return '';
    }

    private static function detectApiBaseUrl(): string
    {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? '';
        $docRoot = rtrim(str_replace('\\', '/', (string) ($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
        if ($docRoot !== '' && is_file($docRoot . '/iot_api_creation.php')) {
            return ($host ? $scheme . '://' . $host : '') . '/iot_api_creation.php';
        }
        if ($docRoot !== '' && is_file($docRoot . '/v8/iot_api_creation.php')) {
            return ($host ? $scheme . '://' . $host : '') . '/v8/iot_api_creation.php';
        }

        return 'https://efactor.tech/v8/iot_api_creation.php';
    }
}
