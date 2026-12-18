<?php

namespace App\Models;

class IotDashboardModel
{
    private $db;

    /** @var array<int, array<int, array<string, mixed>>> */
    private $profileDeviceListCache = array();

    /** @var array<int, array{phone: string, email: string}> */
    private $profileContactCache = array();

    /** @var bool|null */
    private $productHasDeletedColumn = null;

    public function __construct()
    {
        date_default_timezone_set('Asia/Kolkata');
        $this->db = db_connect('default');
        $this->ensureSchema();
    }

    // -------------------------------------------------------------------------
    // Device fetchers
    // -------------------------------------------------------------------------

    public function getDevicesForUser(int $userId, bool $isAdmin = false): array
    {
        // An admin login still sees only this profile. $isAdmin must not drop the filter.
        unset($isAdmin);
        if ($userId <= 0) {
            return array();
        }

        $match = $this->profileOwnershipClause('p', $userId);

        return $this->getDevicesByWhere(
            'WHERE ' . $match['sql'] . $this->activeProductSql('p'),
            $match['params']
        );
    }

    /**
     * Products for this login: user_id, or unassigned rows that match the profile phone/email.
     * Several live rows store the literal string "NULL" in user_id and are owned by phone.
     *
     * @return array{sql: string, params: array<int, string>}
     */
    private function profileOwnershipClause(string $alias, int $userId): array
    {
        $profile = $this->profileContact($userId);
        $sql = '(CAST(' . $alias . '.user_id AS CHAR) = ?';
        $params = array((string) $userId);

        $contact = array();
        if ($profile['phone'] !== '') {
            $contact[] = $alias . '.phone = ?';
            $params[] = $profile['phone'];
        }
        if ($profile['email'] !== '') {
            $contact[] = 'LOWER(TRIM(' . $alias . '.email)) = ?';
            $params[] = strtolower($profile['email']);
        }

        if ($contact !== array()) {
            $sql .= ' OR (
                (' . $alias . '.user_id IS NULL
                    OR TRIM(CAST(' . $alias . '.user_id AS CHAR)) = \'\'
                    OR UPPER(TRIM(CAST(' . $alias . '.user_id AS CHAR))) IN (\'NULL\', \'UNDEFINED\'))
                AND (' . implode(' OR ', $contact) . ')
            )';
        }

        $sql .= ')';

        return array(
            'sql' => $sql,
            'params' => $params,
        );
    }

    /**
     * @return array{phone: string, email: string}
     */
    private function profileContact(int $userId): array
    {
        if (isset($this->profileContactCache[$userId])) {
            return $this->profileContactCache[$userId];
        }

        $contact = array('phone' => '', 'email' => '');
        if ($userId <= 0) {
            $this->profileContactCache[$userId] = $contact;
            return $contact;
        }

        try {
            $select = array();
            if ($this->db->fieldExists('phone', 'users')) {
                $select[] = 'phone';
            }
            if ($this->db->fieldExists('email', 'users')) {
                $select[] = 'email';
            }
            if ($select !== array()) {
                $row = $this->db->table('users')
                    ->select(implode(', ', $select))
                    ->where('id', $userId)
                    ->get()
                    ->getRowArray();
                $contact['phone'] = trim((string) ($row['phone'] ?? ''));
                $contact['email'] = trim((string) ($row['email'] ?? ''));
            }
        } catch (\Throwable $e) {
            log_message('error', 'IoT profileContact: ' . $e->getMessage());
        }

        $this->profileContactCache[$userId] = $contact;

        return $contact;
    }

    /**
     * @param array<int, string> $params
     */
    private function interpolateSql(string $sql, array $params): string
    {
        foreach ($params as $param) {
            $sql = preg_replace('/\?/', $this->db->escape($param), $sql, 1);
        }

        return $sql;
    }

    /**
     * Device list with live node power/online merged from getAllNodesStatus.
     */
    public function getDevicesWithLiveStatus(int $userId, bool $isAdmin = false, string $accessToken = ''): array
    {
        unset($isAdmin);
        if ($userId <= 0) {
            return array();
        }
        if (isset($this->profileDeviceListCache[$userId])) {
            return $this->profileDeviceListCache[$userId];
        }

        // This login's products only. Do not use the token's account list:
        // a shared token, or an admin flag, was pulling every other profile.
        // Remote node status may only update rows already on this profile.
        $localDevices = $this->localDevicesWithLiveStatus($userId, false, $accessToken);
        $localDevices = $this->enrichDualFlagsFromDb($localDevices);
        $remoteNodes = $this->fetchProfileNodesFromNewApi($userId, $accessToken, $localDevices);
        if ($remoteNodes === array()) {
            return $this->finishProfileList($this->attachDualModels($localDevices), $userId);
        }

        $remoteDevices = $this->devicesFromRemoteNodes($remoteNodes, $userId);
        $remoteDevices = (new \App\Libraries\IotSduiSchemaBuilder())->hydrateDevices($remoteDevices, $this->getPublicApiBaseUrl());
        $devices = $this->mergeRemoteLiveStatus($localDevices, $remoteDevices);
        $devices = $this->enrichDualFlagsFromDb($devices);
        $devices = $this->attachDualModels($devices);
        $devices = $this->sortDevicesOnlineFirst($devices);

        return $this->finishProfileList($devices, $userId);
    }

    /**
     * Drop any card that is not this login's efactorproduct row.
     * Remote node payloads and other profiles never become cards.
     *
     * @param array<int, mixed> $devices
     * @return array<int, mixed>
     */
    private function finishProfileList(array $devices, int $userId): array
    {
        $devices = $this->filterDevicesToProfile($devices, $userId);
        $devices = $this->stripProfileMatchFields($devices);
        $this->profileDeviceListCache[$userId] = $devices;

        return $devices;
    }

    /**
     * @param array<int, mixed> $devices
     * @return array<int, mixed>
     */
    private function filterDevicesToProfile(array $devices, int $userId): array
    {
        if ($userId <= 0) {
            return array();
        }

        $profile = $this->profileContact($userId);
        $phone = $profile['phone'];
        $email = strtolower($profile['email']);
        $kept = array();

        foreach ($devices as $device) {
            if (!is_array($device) || empty($device['profile_row'])) {
                continue;
            }

            $rawOwner = trim((string) ($device['owner_user_id'] ?? ''));
            $ownerBlank = ($rawOwner === '' || in_array(strtoupper($rawOwner), array('NULL', 'UNDEFINED', '0'), true));
            if (!$ownerBlank && (int) $rawOwner === $userId) {
                $kept[] = $device;
                continue;
            }
            if (!$ownerBlank) {
                continue;
            }

            $devicePhone = trim((string) ($device['owner_phone'] ?? ''));
            $deviceEmail = strtolower(trim((string) ($device['owner_email'] ?? '')));
            $phoneMatch = ($phone !== '' && $devicePhone !== '' && $devicePhone === $phone);
            $emailMatch = ($email !== '' && $deviceEmail !== '' && $deviceEmail === $email);
            if ($phoneMatch || $emailMatch) {
                $kept[] = $device;
            }
        }

        return array_values($kept);
    }

    /**
     * @param array<int, mixed> $devices
     * @return array<int, mixed>
     */
    private function stripProfileMatchFields(array $devices): array
    {
        foreach ($devices as $index => $device) {
            if (!is_array($device)) {
                continue;
            }
            unset(
                $devices[$index]['profile_row'],
                $devices[$index]['owner_user_id'],
                $devices[$index]['owner_phone'],
                $devices[$index]['owner_email'],
                $devices[$index]['access_token']
            );
        }

        return $devices;
    }

    private function activeProductSql(string $alias): string
    {
        if ($this->productHasDeletedColumn === null) {
            try {
                $this->productHasDeletedColumn = $this->db->fieldExists('deleted', 'efactorproduct');
            } catch (\Throwable $e) {
                $this->productHasDeletedColumn = false;
                log_message('error', 'IoT deleted-column check: ' . $e->getMessage());
            }
        }

        if (!$this->productHasDeletedColumn) {
            return '';
        }

        return ' AND IFNULL(' . $alias . '.deleted, 0) = 0';
    }

    /**
     * Same rows the app gets from v8/iot_api_creation.php?action=get_iot_devices.
     * Phone/email owned rows that the token query misses are appended.
     * Null means the shared query could not run, so the caller keeps its own list.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function devicesFromSharedIotApi(int $userId, string $accessToken): ?array
    {
        $this->loadSharedIotApi();
        if (!function_exists('iot_devices_with_live_status')) {
            return null;
        }

        if ($accessToken === '') {
            $accessToken = $this->getSavedAccessToken($userId, false);
        }
        if ($accessToken === '') {
            return null;
        }

        $mysqli = $this->getMysqliConnection();
        if (!$mysqli instanceof \mysqli) {
            return null;
        }

        try {
            $shared = iot_devices_with_live_status($mysqli, $accessToken);
        } catch (\Throwable $e) {
            log_message('error', 'IoT shared device list failed: ' . $e->getMessage());
            return null;
        }
        if (!is_array($shared)) {
            return null;
        }

        $devices = array();
        $seen = array();
        foreach ($shared as $device) {
            if (!is_array($device)) {
                continue;
            }
            $devices[] = $device;
            $this->rememberDeviceNodeKeys($seen, $device);
        }

        foreach ($this->getDevicesForUser($userId, false) as $device) {
            if (!is_array($device)) {
                continue;
            }
            $key = $this->deviceNodeKey($device['node_id'] ?? '');
            if ($key !== '' && isset($seen[$key])) {
                continue;
            }
            $devices[] = $device;
            $this->rememberDeviceNodeKeys($seen, $device);
        }

        if (count($devices) !== count($shared)) {
            $devices = $this->attachDualModels($devices);
            $devices = $this->sortDevicesOnlineFirst($devices);
        }

        return array_values($devices);
    }

    /**
     * Load v8/iot_api_creation.php for function reuse. Its library return
     * must not cancel the caller, so this method does nothing after the include.
     */
    private function loadSharedIotApi(): void
    {
        if (function_exists('iot_devices_with_live_status')) {
            return;
        }
        if (!defined('IOT_API_LIBRARY_ONLY')) {
            define('IOT_API_LIBRARY_ONLY', true);
        }
        $library = rtrim((string) (defined('FCPATH') ? FCPATH : dirname(__DIR__, 2) . DIRECTORY_SEPARATOR), '/\\')
            . DIRECTORY_SEPARATOR . 'v8' . DIRECTORY_SEPARATOR . 'iot_api_creation.php';
        if (is_file($library)) {
            require_once $library;
        }
    }

    /**
     * @param array<string, bool> $seen
     * @param array<string, mixed> $device
     */
    private function rememberDeviceNodeKeys(array &$seen, array $device): void
    {
        $this->rememberOneNodeKey($seen, $device['node_id'] ?? '');
        $components = $device['dual_components'] ?? array();
        if (!is_array($components)) {
            return;
        }
        foreach ($components as $component) {
            if (is_array($component)) {
                $this->rememberOneNodeKey($seen, $component['node_id'] ?? '');
            }
        }
    }

    /**
     * @param array<string, bool> $seen
     */
    private function rememberOneNodeKey(array &$seen, $nodeId): void
    {
        $key = $this->deviceNodeKey($nodeId);
        if ($key !== '') {
            $seen[$key] = true;
        }
    }

    private function deviceNodeKey($nodeId): string
    {
        $nodeId = strtolower(trim((string) $nodeId));
        if ($nodeId === '') {
            return '';
        }
        $plain = preg_replace('/^socket_/i', '', $nodeId);

        return is_string($plain) && $plain !== '' ? $plain : $nodeId;
    }

    /**
     * Previous dashboard list: efactorproduct rows plus local live status.
     * Used when getAllNodesStatus cannot be reached for this profile.
     */
    private function localDevicesWithLiveStatus(int $userId, bool $isAdmin = false, string $accessToken = ''): array
    {
        $devices = $this->getDevicesForUser($userId, false);
        if ($devices === array()) {
            return array();
        }

        if ($accessToken === '') {
            $accessToken = $this->getSavedAccessToken($userId, false, $devices);
        }

        $mysqli = $this->getMysqliConnection();
        if ($mysqli instanceof \mysqli && $accessToken !== '') {
            try {
                $payload = (new \App\Libraries\IotNodesStatusBuilder())->build($mysqli, $accessToken, $userId);
                $allNodes = is_array($payload['all_nodes'] ?? null) ? $payload['all_nodes'] : array();
                $devices = (new \App\Libraries\IotNodesStatusBuilder())->enrichDevicesLiveState($mysqli, $devices, $allNodes, $userId);
            } catch (\Throwable $e) {
                log_message('error', 'IoT live device status merge failed: ' . $e->getMessage());
            }
        }

        return (new \App\Libraries\IotSduiSchemaBuilder())->hydrateDevices($devices, $this->getPublicApiBaseUrl());
    }

    /**
     * Profile tokens to try against newapi getAllNodesStatus.
     * The raw token is sent. A Bearer prefix makes this API return an empty list.
     * Expired JWTs are included because newapi matches the stored token string.
     *
     * @param array<int, array<string, mixed>> $localDevices
     * @return array<int, string>
     */
    private function profileNodesApiTokens(int $userId, string $preferred, array $localDevices): array
    {
        $tokens = array();
        $add = function (string $token) use (&$tokens): void {
            $token = trim($token);
            if ($token === '' || $this->isPlaceholderToken($token)) {
                return;
            }
            if (!in_array($token, $tokens, true)) {
                $tokens[] = $token;
            }
        };

        $add($this->fetchAccessTokenFromUsersRaw($userId));
        $add($preferred);
        $add($this->fetchRawProductAccessToken($userId));
        $add($this->pickAccessTokenFromDevices($localDevices, false));

        return $tokens;
    }

    /**
     * Newest product token for this profile, including expired JWTs.
     */
    private function fetchRawProductAccessToken(int $userId): string
    {
        if ($userId <= 0) {
            return '';
        }

        try {
            $row = $this->db->query("
                SELECT access_token
                FROM efactorproduct
                WHERE user_id = ?
                  AND access_token IS NOT NULL
                  AND TRIM(access_token) != ''
                  AND UPPER(TRIM(access_token)) NOT IN ('NULL', 'UNDEFINED')
                ORDER BY id DESC
                LIMIT 1
            ", array($userId))->getRowArray();
            $token = trim((string) ($row['access_token'] ?? ''));
            if ($token !== '' && !$this->isPlaceholderToken($token)) {
                return $token;
            }
        } catch (\Throwable $e) {
            log_message('error', 'IoT fetchRawProductAccessToken: ' . $e->getMessage());
        }

        return '';
    }

    /**
     * @param array<int, array<string, mixed>> $localDevices
     * @return array<int, array<string, mixed>>
     */
    private function fetchProfileNodesFromNewApi(int $userId, string $accessToken, array $localDevices): array
    {
        foreach ($this->profileNodesApiTokens($userId, $accessToken, $localDevices) as $token) {
            $payload = $this->fetchNewApiAllNodesStatus($token);
            if (!is_array($payload)) {
                continue;
            }
            $nodes = $payload['all_nodes'] ?? null;
            if (is_array($nodes) && $nodes !== array()) {
                return $nodes;
            }
        }

        return array();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchNewApiAllNodesStatus(string $accessToken): ?array
    {
        $accessToken = trim($accessToken);
        if ($accessToken === '') {
            return null;
        }

        $url = 'https://efactor.tech/v8/newapi.php?action=getAllNodesStatus';
        $headerLines = array(
            'Accept: application/json',
            'Authorization: ' . $accessToken,
            'User-Agent:',
        );

        try {
            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                if ($ch !== false) {
                    $curlOptions = array(
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_HTTPHEADER => $headerLines,
                        CURLOPT_TIMEOUT => 25,
                        CURLOPT_CONNECTTIMEOUT => 8,
                        CURLOPT_USERAGENT => '',
                        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                    );
                    $caFile = $this->resolveCaBundlePath();
                    if ($caFile !== '') {
                        $curlOptions[CURLOPT_CAINFO] = $caFile;
                    }
                    curl_setopt_array($ch, $curlOptions);
                    $raw = curl_exec($ch);
                    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);
                    if (is_string($raw) && $raw !== '' && $status >= 200 && $status < 300) {
                        $body = json_decode($raw, true);
                        $accepted = $this->acceptNewApiNodesPayload($body, $accessToken);
                        if (is_array($accepted)) {
                            return $accepted;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            log_message('error', 'IoT newapi getAllNodesStatus curl failed: ' . $e->getMessage());
        }

        $onServer = $this->fetchNewApiByCurl(
            'http://127.0.0.1/v8/newapi.php?action=getAllNodesStatus',
            $accessToken,
            array('Host: efactor.tech'),
            5
        );
        if (is_array($onServer)) {
            return $onServer;
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            $viaWindows = $this->fetchNewApiViaPowerShell($accessToken);
            if (is_array($viaWindows)) {
                return $viaWindows;
            }
        }

        $ssl = array(
            'verify_peer' => true,
            'verify_peer_name' => true,
        );
        $caFile = $this->resolveCaBundlePath();
        if ($caFile !== '') {
            $ssl['cafile'] = $caFile;
        }
        $context = stream_context_create(array(
            'http' => array(
                'method' => 'GET',
                'timeout' => 25,
                'header' => implode("\r\n", $headerLines) . "\r\n",
                'ignore_errors' => true,
                'user_agent' => '',
            ),
            'ssl' => $ssl,
        ));
        $raw = @file_get_contents($url, false, $context);
        if (!is_string($raw) || $raw === '') {
            log_message('error', 'IoT newapi getAllNodesStatus unreachable for profile.');
            return null;
        }

        $body = json_decode($raw, true);
        $accepted = $this->acceptNewApiNodesPayload($body, $accessToken);
        if (is_array($accepted)) {
            return $accepted;
        }

        return $this->fetchNewApiViaPowerShell($accessToken);
    }

    /**
     * @param array<int, string> $extraHeaders
     * @return array<string, mixed>|null
     */
    private function fetchNewApiByCurl(string $url, string $accessToken, array $extraHeaders = array(), int $timeout = 25): ?array
    {
        if (!function_exists('curl_init') || $accessToken === '') {
            return null;
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }

        $options = array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => array_merge(array(
                'Accept: application/json',
                'Authorization: ' . $accessToken,
            ), $extraHeaders),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(4, $timeout),
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        );
        if (stripos($url, 'https://') === 0) {
            $caFile = $this->resolveCaBundlePath();
            if ($caFile !== '') {
                $options[CURLOPT_CAINFO] = $caFile;
            }
        }
        curl_setopt_array($ch, $options);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (!is_string($raw) || $raw === '' || $status < 200 || $status >= 300) {
            return null;
        }

        return $this->acceptNewApiNodesPayload(json_decode($raw, true), $accessToken);
    }

    /**
     * Keep a payload only when this profile token was actually applied.
     * A hostname echo with an empty node list means the Authorization header was dropped.
     *
     * @param mixed $body
     * @return array<string, mixed>|null
     */
    private function acceptNewApiNodesPayload($body, string $accessToken): ?array
    {
        if (!is_array($body) || !array_key_exists('all_nodes', $body) || !is_array($body['all_nodes'])) {
            return null;
        }
        if ($body['all_nodes'] !== array()) {
            return $body;
        }

        $echo = trim((string) ($body['token'] ?? ''));
        if ($echo !== '' && hash_equals($accessToken, $echo)) {
            return $body;
        }

        return null;
    }

    /**
     * Windows fallback. PHP cURL on this machine can lose the Authorization header
     * at the remote server; .NET HttpWebRequest delivers the same header.
     *
     * @return array<string, mixed>|null
     */
    private function fetchNewApiViaPowerShell(string $accessToken): ?array
    {
        if (DIRECTORY_SEPARATOR !== '\\' || $accessToken === '') {
            return null;
        }

        $scriptPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'iot_nodes_status.ps1';
        if (!is_file($scriptPath)) {
            $scriptBody = implode("\n", array(
                '$tok = [Console]::In.ReadToEnd().Trim()',
                '$url = \'https://efactor.tech/v8/newapi.php?action=getAllNodesStatus\'',
                '$req = [System.Net.HttpWebRequest]::Create($url)',
                '$req.Method = \'GET\'',
                '$req.Timeout = 30000',
                '$req.Headers.Add(\'Authorization\', $tok)',
                '$res = $req.GetResponse()',
                '$reader = New-Object System.IO.StreamReader($res.GetResponseStream())',
                '[Console]::Out.Write($reader.ReadToEnd())',
            ));
            file_put_contents($scriptPath, $scriptBody);
        }
        $command = 'powershell.exe -NoProfile -NonInteractive -File ' . escapeshellarg($scriptPath);
        $descriptors = array(
            0 => array('pipe', 'r'),
            1 => array('pipe', 'w'),
            2 => array('pipe', 'w'),
        );
        $pipes = array();
        $process = proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            return null;
        }

        fwrite($pipes[0], $accessToken);
        fclose($pipes[0]);
        $raw = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $body = json_decode($raw, true);

        return $this->acceptNewApiNodesPayload($body, $accessToken);
    }

    /**
     * CA bundle for this PHP build. Local AMPPS does not set curl.cainfo.
     */
    private function resolveCaBundlePath(): string
    {
        foreach (array((string) ini_get('curl.cainfo'), (string) ini_get('openssl.cafile')) as $configured) {
            $configured = trim($configured);
            if ($configured !== '' && is_file($configured)) {
                return $configured;
            }
        }

        $candidates = array();
        if (defined('PHP_BINARY')) {
            $candidates[] = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'extras' . DIRECTORY_SEPARATOR . 'ssl' . DIRECTORY_SEPARATOR . 'cacert.pem';
        }
        $candidates[] = 'C:\\Program Files\\Ampps\\php82\\extras\\ssl\\cacert.pem';
        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return '';
    }

    /**
     * Turn getAllNodesStatus nodes into dashboard cards.
     * Names, brand, and model image stay on the efactorproduct row when one exists.
     *
     * @param array<int, array<string, mixed>> $allNodes
     * @return array<int, array<string, mixed>>
     */
    private function devicesFromRemoteNodes(array $allNodes, int $userId): array
    {
        $flat = array();
        $nodeIds = array();
        foreach ($allNodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $parentId = trim((string) ($node['node_id'] ?? ''));
            $online = $this->remoteNodeIsOnline($node);
            $children = isset($node['devices']) && is_array($node['devices']) ? $node['devices'] : array();
            if ($children === array() && $parentId !== '') {
                $children = array(array('id' => $parentId, 'power' => false, 'name' => ''));
            }
            foreach ($children as $child) {
                if (!is_array($child)) {
                    continue;
                }
                $nodeId = trim((string) ($child['id'] ?? $parentId));
                if ($nodeId === '') {
                    continue;
                }
                $key = strtolower($nodeId);
                if (isset($flat[$key])) {
                    continue;
                }
                $flat[$key] = array(
                    'node_id' => $nodeId,
                    'name' => trim((string) ($child['name'] ?? '')),
                    'power' => \App\Libraries\IotDeviceNormalizer::isPowerOn($child['power'] ?? null),
                    'online' => $online,
                );
                $nodeIds[] = $nodeId;
            }
        }

        $catalog = $this->catalogDevicesByNodeId($nodeIds, $userId);
        $apiBase = $this->getPublicApiBaseUrl();
        $devices = array();
        foreach ($flat as $key => $live) {
            $device = $catalog[$key] ?? null;
            if (!is_array($device)) {
                $label = $live['name'] !== '' ? $live['name'] : 'Device';
                $device = \App\Libraries\IotDeviceNormalizer::fromRow(array(
                    'id' => $live['node_id'],
                    'node_id' => $live['node_id'],
                    'user_id' => $userId,
                    'name' => $label,
                    'device_type' => $label,
                    'internet' => $live['online'] ? 'true' : 'false',
                    'power' => $live['power'] ? 'true' : 'false',
                ), $apiBase);
            } elseif ($this->deviceLabel($device) === '' && $live['name'] !== '') {
                $device['product_name'] = $live['name'];
                $device['name'] = $live['name'];
            }

            $device['node_id'] = $live['node_id'];
            $device['online'] = $live['online'];
            $device['status'] = $live['online'] ? 'Online' : 'Offline';
            $device['power'] = $live['power'];
            $device['powerOn'] = $live['power'];
            $devices[] = $device;
        }

        return $devices;
    }

    /**
     * @param array<string, mixed> $node
     */
    private function remoteNodeIsOnline(array $node): bool
    {
        $connected = $node['status']['connectivity']['connected'] ?? 'false';
        return \App\Libraries\IotDeviceNormalizer::isOnline($connected);
    }

    /**
     * @param array<string, mixed> $device
     */
    private function deviceLabel(array $device): string
    {
        foreach (array('product_name', 'productName', 'name') as $key) {
            $value = trim((string) ($device[$key] ?? ''));
            if ($value !== '' && strtoupper($value) !== 'NULL') {
                return $value;
            }
        }

        return '';
    }

    /**
     * Dashboard catalogue (brand, model, model image) keyed by node id.
     * This profile's efactorproduct row wins when the same node exists more than once.
     *
     * @param array<int, string> $nodeIds
     * @return array<string, array<string, mixed>>
     */
    private function catalogDevicesByNodeId(array $nodeIds, int $userId): array
    {
        $nodeIds = array_values(array_unique(array_filter(array_map(static function ($nodeId): string {
            return trim((string) $nodeId);
        }, $nodeIds), static function (string $nodeId): bool {
            return $nodeId !== '';
        })));
        if ($nodeIds === array()) {
            return array();
        }

        $byNode = array();
        foreach (array_chunk($nodeIds, 80) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $rows = $this->getDevicesByWhere('WHERE p.node_id IN (' . $placeholders . ')', $chunk);
            foreach ($rows as $device) {
                if (!is_array($device)) {
                    continue;
                }
                $key = strtolower(trim((string) ($device['node_id'] ?? '')));
                if ($key === '') {
                    continue;
                }
                $existing = $byNode[$key] ?? null;
                if (!is_array($existing)) {
                    $byNode[$key] = $device;
                    continue;
                }
                $existingUser = (int) ($existing['user_id'] ?? 0);
                $rowUser = (int) ($device['user_id'] ?? 0);
                if ($userId > 0 && $rowUser === $userId && $existingUser !== $userId) {
                    $byNode[$key] = $device;
                }
            }
        }

        return $byNode;
    }

    /**
     * Copy live online/power onto this profile's products.
     * Nodes that are not on the profile stay off the list.
     *
     * @param array<int, array<string, mixed>> $localDevices
     * @param array<int, array<string, mixed>> $remoteDevices
     * @return array<int, array<string, mixed>>
     */
    private function mergeRemoteLiveStatus(array $localDevices, array $remoteDevices): array
    {
        $byNode = array();
        foreach ($localDevices as $index => $device) {
            if (!is_array($device)) {
                continue;
            }
            $key = strtolower(trim((string) ($device['node_id'] ?? '')));
            if ($key === '' || isset($byNode[$key])) {
                continue;
            }
            $byNode[$key] = $index;
        }

        foreach ($remoteDevices as $remote) {
            if (!is_array($remote)) {
                continue;
            }
            $key = strtolower(trim((string) ($remote['node_id'] ?? '')));
            if ($key === '') {
                continue;
            }

            if (!isset($byNode[$key]) || !is_array($localDevices[$byNode[$key]] ?? null)) {
                continue;
            }

            $index = $byNode[$key];
            $online = !empty($remote['online']);
            $power = !empty($remote['powerOn']) || !empty($remote['power']);
            $localDevices[$index]['online'] = $online;
            $localDevices[$index]['internet'] = $online ? 'true' : 'false';
            $localDevices[$index]['status'] = $online ? 'Online' : 'Offline';
            $localDevices[$index]['power'] = $power;
            $localDevices[$index]['powerOn'] = $power;
            if ($this->deviceLabel($localDevices[$index]) === '' && $this->deviceLabel($remote) !== '') {
                $label = $this->deviceLabel($remote);
                $localDevices[$index]['product_name'] = $label;
                $localDevices[$index]['name'] = $label;
            }
        }

        return $localDevices;
    }

    /**
     * Fill dual_mode/dual_id from efactorproduct for any device missing those flags.
     * Dynamic by node_id — no hardcoded pairs.
     *
     * @param array<int, mixed> $devices
     * @return array<int, mixed>
     */
    private function enrichDualFlagsFromDb(array $devices): array
    {
        $need = array();
        foreach ($devices as $device) {
            if (!is_array($device)) {
                continue;
            }
            $nodeId = trim((string) ($device['node_id'] ?? ''));
            if ($nodeId === '') {
                continue;
            }
            $mode = trim((string) ($device['dual_mode'] ?? ''));
            $dualId = trim((string) ($device['dual_id'] ?? ''));
            if ($mode !== '' && $dualId !== '') {
                continue;
            }
            $need[strtolower($nodeId)] = $nodeId;
        }

        if ($need === array()) {
            return $devices;
        }

        $nodeIds = array_values($need);
        $flagsByNode = array();
        foreach (array_chunk($nodeIds, 80) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            try {
                $rows = $this->db->query(
                    "SELECT node_id, dual_mode, dual_id
                     FROM efactorproduct
                     WHERE node_id IN ({$placeholders})
                     ORDER BY id DESC",
                    $chunk
                )->getResultArray();
            } catch (\Throwable $e) {
                log_message('error', 'IoT enrichDualFlagsFromDb failed: ' . $e->getMessage());
                return $devices;
            }
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $key = strtolower(trim((string) ($row['node_id'] ?? '')));
                if ($key === '' || isset($flagsByNode[$key])) {
                    continue;
                }
                $flagsByNode[$key] = array(
                    'dual_mode' => trim((string) ($row['dual_mode'] ?? '')),
                    'dual_id' => trim((string) ($row['dual_id'] ?? '')),
                );
            }
        }

        if ($flagsByNode === array()) {
            return $devices;
        }

        foreach ($devices as $index => $device) {
            if (!is_array($device)) {
                continue;
            }
            $key = strtolower(trim((string) ($device['node_id'] ?? '')));
            if ($key === '' || !isset($flagsByNode[$key])) {
                continue;
            }
            $flags = $flagsByNode[$key];
            if (trim((string) ($device['dual_mode'] ?? '')) === '' && $flags['dual_mode'] !== '') {
                $devices[$index]['dual_mode'] = $flags['dual_mode'];
            }
            if (trim((string) ($device['dual_id'] ?? '')) === '' && $flags['dual_id'] !== '') {
                $devices[$index]['dual_id'] = $flags['dual_id'];
                $devices[$index]['dual_peer_node_id'] = $flags['dual_id'];
            }
        }

        return $devices;
    }

    /**
     * @param array<int, mixed> $devices
     * @return array<int, mixed>
     */
    public function attachDualModels(array $devices): array
    {
        $mysqli = $this->getMysqliConnection();
        if (!$mysqli instanceof \mysqli) {
            return $devices;
        }

        try {
            return \App\Libraries\IotDualModelResolver::attach($mysqli, $devices);
        } catch (\Throwable $e) {
            log_message('error', 'IoT dual model attach failed: ' . $e->getMessage());
            return $devices;
        }
    }

    /**
     * @param array<int, array<string, mixed>> $devices
     * @return array<string, mixed>|null
     */
    public function findDeviceByNodeId(array $devices, string $nodeId): ?array
    {
        $nodeId = trim($nodeId);
        if ($nodeId === '') {
            return null;
        }

        $wanted = array(strtolower($nodeId));
        $plain = preg_replace('/^socket_/i', '', $nodeId);
        if (is_string($plain) && $plain !== '') {
            $wanted[] = strtolower($plain);
        }
        if (stripos($nodeId, 'socket_') !== 0) {
            $wanted[] = strtolower('socket_' . $nodeId);
        }
        $wanted = array_values(array_unique($wanted));

        foreach ($devices as $device) {
            if (!is_array($device)) {
                continue;
            }
            $id = strtolower(trim((string) ($device['node_id'] ?? '')));
            if ($id === '') {
                continue;
            }
            $plainId = strtolower((string) preg_replace('/^socket_/i', '', $id));
            if (in_array($id, $wanted, true) || ($plainId !== '' && in_array($plainId, $wanted, true))) {
                return $device;
            }
        }

        return null;
    }

    /**
     * Dashboard cards for models inside one dual device.
     * Vendor duals reuse the parent node. Hardware dual_mode pairs use each peer's node_id.
     *
     * @param array<string, mixed> $parent
     * @return array<int, array<string, mixed>>
     */
    public function buildDualComponentCards(array $parent): array
    {
        $components = isset($parent['dual_components']) && is_array($parent['dual_components'])
            ? $parent['dual_components']
            : array();
        $parentNodeId = trim((string) ($parent['node_id'] ?? ''));
        $parentOnline = !empty($parent['online']);
        $parentPower = !empty($parent['powerOn']) || !empty($parent['power']);
        $parentBrand = trim((string) ($parent['brand_name'] ?? $parent['brandName'] ?? ''));
        $parentLogo = trim((string) ($parent['brand_logo'] ?? $parent['brandLogo'] ?? ''));
        $isHardwarePair = strtolower(trim((string) ($parent['dual_pair_source'] ?? ''))) === 'hardware';
        $cards = array();

        foreach ($components as $component) {
            if (!is_array($component)) {
                continue;
            }
            $componentId = (int) ($component['id'] ?? 0);
            if ($componentId <= 0) {
                continue;
            }
            $modelName = trim((string) ($component['model_name'] ?? ''));
            $modelNumber = trim((string) ($component['model_number'] ?? ''));
            $modelNo = $modelNumber !== '' ? $modelNumber : $modelName;
            $label = trim((string) ($component['description'] ?? ''));
            if ($label === '') {
                $label = trim((string) ($component['slot_label'] ?? ''));
            }
            if ($label === '') {
                $label = $modelName !== '' ? $modelName : ($modelNo !== '' ? $modelNo : 'Device');
            }
            $brand = trim((string) ($component['brand'] ?? ''));
            if ($brand === '') {
                $brand = $parentBrand !== '' ? $parentBrand : 'Efactor';
            }
            $category = trim((string) ($component['category'] ?? ''));
            $brandLogo = trim((string) ($component['brand_logo'] ?? ''));
            if ($brandLogo === '' && $parentLogo !== '' && ($brand === '' || strcasecmp($brand, $parentBrand) === 0)) {
                $brandLogo = $parentLogo;
            }
            $logo = trim((string) ($component['model_logo'] ?? ''));
            $image = $logo;
            if ($image !== '' && !preg_match('#^https?://#i', $image) && strpos($image, '/') === false) {
                $image = 'files/model_logo/' . $image;
            }

            $nodeId = trim((string) ($component['node_id'] ?? ''));
            if ($nodeId === '') {
                $nodeId = $parentNodeId;
            }
            $online = array_key_exists('online', $component)
                ? !empty($component['online'])
                : $parentOnline;
            $power = array_key_exists('power', $component)
                ? !empty($component['power'])
                : $parentPower;
            $status = trim((string) ($component['status'] ?? ''));
            if ($status === '') {
                $status = $online ? 'Online' : 'Offline';
            }

            $card = $this->normalizeDevice(array(
                'id' => 'dual-component-' . $componentId . ($nodeId !== '' ? '-' . substr(md5($nodeId), 0, 8) : ''),
                'user_id' => $parent['user_id'] ?? null,
                'node_id' => $nodeId,
                'name' => $label,
                'device_type' => $category,
                'vendor_name' => $brand,
                'internet' => $online ? 'true' : 'false',
                'power' => $power ? 'true' : 'false',
                'model_name' => $modelName,
                'model_number' => $modelNumber,
                'brand_logo' => $brandLogo,
                'product_image' => $image,
                'dual_mode' => $isHardwarePair ? 'enable' : '',
                'dual_id' => $isHardwarePair ? $parentNodeId : '',
            ));
            $card['status'] = $status;
            $card['online'] = $online;
            $card['power'] = $power;
            $card['powerOn'] = $power;
            $card['is_dual'] = false;
            $card['is_dual_component'] = true;
            $card['model_type'] = 'normal';
            $card['dual_model_id'] = (int) ($parent['dual_model_id'] ?? 0);
            $card['dual_pair_source'] = (string) ($parent['dual_pair_source'] ?? '');
            $card['dual_components'] = array();
            $card['component_id'] = $componentId;
            $card['slot_no'] = (int) ($component['slot_no'] ?? 0);
            $uiPath = trim((string) ($component['ui_path'] ?? ''));
            if ($uiPath === '') {
                $uiPath = 'items/view_page_ui/' . $componentId
                    . '?modelno=' . rawurlencode($modelNo)
                    . ($nodeId !== '' ? '&node_id=' . rawurlencode($nodeId) : '');
            }
            $card['view_url'] = site_url($uiPath);
            $cards[] = $card;
        }

        return $cards;
    }

    public function getNodeIdsForUser(int $userId, bool $isAdmin = false): array
    {
        $builder = $this->db->table('efactorproduct')
            ->select('node_id')
            ->where('node_id IS NOT NULL', null, false)
            ->where('node_id !=', '');

        unset($isAdmin);
        if ($userId <= 0) {
            return array();
        }
        $match = $this->profileOwnershipClause('efactorproduct', $userId);
        $builder->where($this->interpolateSql($match['sql'] . $this->activeProductSql('efactorproduct'), $match['params']), null, false);

        $rows    = $builder->orderBy('id', 'DESC')->get()->getResultArray();
        $nodeIds = array();
        foreach ($rows as $row) {
            $nodeId = trim((string) ($row['node_id'] ?? ''));
            if ($nodeId !== '' && !in_array($nodeId, $nodeIds, true)) {
                $nodeIds[] = $nodeId;
            }
        }

        return $nodeIds;
    }

    public function getProductsForUserName(int $userId, string $name, bool $isAdmin = false): array
    {
        $name = trim($name);
        if ($name === '') {
            return array();
        }

        unset($isAdmin);
        if ($userId <= 0) {
            return array();
        }
        $match = $this->profileOwnershipClause('p', $userId);
        $whereParts = array(
            $match['sql'] . $this->activeProductSql('p'),
            '(p.vendor_name = ? OR p.vendor_type = ? OR p.device_type = ? OR p.name = ?)',
        );
        $params = array_merge($match['params'], array($name, $name, $name, $name));

        return $this->stripProfileMatchFields(
            $this->getDevicesByWhere('WHERE ' . implode(' AND ', $whereParts), $params)
        );
    }

    public function getDevicesByAccessToken(string $accessToken): array
    {
        return $this->getDevicesByWhere('WHERE p.access_token = ?', array($accessToken));
    }

    // -------------------------------------------------------------------------
    // Schema — build (production-grade)
    // -------------------------------------------------------------------------

    /**
     * Build a production-level IoT SDUI dashboard schema (v2.2.1).
     */
    public function buildSchema(array $devices, int $userId = 0, string $accessToken = ''): array
    {
        $builder = new \App\Libraries\IotSduiSchemaBuilder();

        return $builder->build(
            $devices,
            $userId,
            $accessToken,
            $this->getPublicApiBaseUrl(),
            site_url('iot-dashboard/api')
        );
    }

    /**
     * Build schema with live device/node metrics and persist to both schema tables.
     *
     * @return array{schema: array<string, mixed>, save: array<string, mixed>, access_token: string}
     */
    public function generateAndPersistSchema(int $userId, bool $isAdmin = false, string $accessToken = ''): array
    {
        $devices = $this->getDevicesForUser($userId, $isAdmin);
        if ($accessToken === '') {
            // Prefer users.access_token so brand-new accounts (0 devices) still get a schema.
            $accessToken = $this->resolveOnboardingAccessToken($userId, $isAdmin, $devices);
        }
        if ($accessToken === '') {
            $accessToken = $this->getSavedAccessToken($userId, $isAdmin, $devices);
        }

        $devices = $this->getDevicesWithLiveStatus($userId, $isAdmin, $accessToken);
        $builder = new \App\Libraries\IotSduiSchemaBuilder();
        $apiBase = $this->getPublicApiBaseUrl();
        $schema = $builder->build(
            $devices,
            $userId,
            $accessToken,
            $apiBase,
            site_url('iot-dashboard/api')
        );

        $allNodes = array();
        $mysqli = $this->getMysqliConnection();
        if ($mysqli instanceof \mysqli && $accessToken !== '') {
            try {
                $nodesPayload = (new \App\Libraries\IotNodesStatusBuilder())->build($mysqli, $accessToken, $userId);
                $allNodes = is_array($nodesPayload['all_nodes'] ?? null) ? $nodesPayload['all_nodes'] : array();
            } catch (\Throwable $e) {
                log_message('error', 'IoT generateAndPersistSchema nodes status: ' . $e->getMessage());
            }
        }

        $schema = $builder->applyLiveMetrics($schema, $devices, $apiBase, $allNodes, false);
        $schema['savedAt'] = date('c');
        $schema['savedDate'] = date('Y-m-d');
        $schema['savedTime'] = date('H:i:s');
        $schema['savedTimezone'] = date_default_timezone_get();
        $schema['userId'] = $userId > 0 ? $userId : ($schema['userId'] ?? null);
        $schema = $this->stampSchemaSourceFingerprint($schema, $devices, $accessToken);

        $saveResult = $this->saveGeneratedSchema($userId, $schema, $accessToken);

        return array(
            'schema' => $schema,
            'save' => $saveResult,
            'access_token' => $accessToken,
        );
    }

    /**
     * Ensure an IoT SDUI schema exists for this user (empty-device shell is fine).
     * Used on first app/web access so users never need to click "Skema Generate".
     *
     * @return array{success: bool, schema: array<string, mixed>, access_token: string, created: bool, message?: string}
     */
    public function ensureSchemaForUser(int $userId, bool $isAdmin = false): array
    {
        if ($userId <= 0) {
            return array(
                'success' => false,
                'schema' => array(),
                'access_token' => '',
                'created' => false,
                'message' => 'Not signed in.',
            );
        }

        $existing = $this->getGeneratedSchema($userId);
        $devices = $this->getDevicesWithLiveStatus($userId, $isAdmin);
        $accessToken = $this->resolveOnboardingAccessToken($userId, $isAdmin, $devices);
        if ($accessToken === '') {
            $accessToken = $this->getSavedAccessToken($userId, $isAdmin, $devices);
        }

        $sourceFp = $this->devicesSourceFingerprint($devices, $accessToken);
        $storedFp = $existing === array() ? '' : $this->readSchemaSourceFingerprint($existing);
        $fingerprintStale = ($sourceFp !== '' && $storedFp !== $sourceFp);

        $needsCreate = ($existing === array()
            || empty($existing['dataSources'])
            || empty($existing['schemaVersion'])
            || !\App\Libraries\IotSduiSchemaBuilder::isSduiCapable($existing)
            || $fingerprintStale);

        if (!$needsCreate) {
            return array(
                'success' => true,
                'schema' => $existing,
                'access_token' => $accessToken,
                'created' => false,
            );
        }

        try {
            $generated = $this->generateAndPersistSchema($userId, $isAdmin, $accessToken);
            $schema = is_array($generated['schema'] ?? null) ? $generated['schema'] : array();
            if ($schema === array()) {
                $schema = $this->getSharedIotSchemaTemplate();
            }
            return array(
                'success' => $schema !== array(),
                'schema' => $schema,
                'access_token' => (string) ($generated['access_token'] ?? $accessToken),
                'created' => true,
                'message' => $schema !== array() ? 'IoT schema auto-generated.' : 'Schema generation returned empty.',
            );
        } catch (\Throwable $e) {
            log_message('error', 'IoT ensureSchemaForUser failed: ' . $e->getMessage());
            if ($existing === array()) {
                $existing = $this->getSharedIotSchemaTemplate();
            }
            return array(
                'success' => $existing !== array(),
                'schema' => $existing,
                'access_token' => $accessToken,
                'created' => false,
                'message' => $e->getMessage(),
            );
        }
    }
    // -------------------------------------------------------------------------
    // Schema — save / retrieve (CI session path, keyed by user_id)
    // -------------------------------------------------------------------------

    public function saveGeneratedSchema(int $userId, array $schema, string $accessToken = ''): array
    {
        $this->ensureSchema();

        $now         = date('Y-m-d H:i:s');
        $schemaJson  = json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $version     = isset($schema['schemaVersion']) ? (string) $schema['schemaVersion'] : '2.3.2';
        $tokenHash   = $accessToken !== '' ? hash('sha256', $accessToken) : '';

        $sql = "
            INSERT INTO iot_dashboard_schemas
                (user_id, access_token, access_token_hash, schema_json, schema_version, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                access_token      = VALUES(access_token),
                access_token_hash = VALUES(access_token_hash),
                schema_json       = VALUES(schema_json),
                schema_version    = VALUES(schema_version),
                updated_at        = VALUES(updated_at)
        ";

        $params = array($userId, $accessToken, $tokenHash, $schemaJson, $version, $now, $now);

        try {
            $saved = (bool) $this->db->query($sql, $params);
        } catch (\Throwable $e) {
            log_message('error', 'IoT saveGeneratedSchema first attempt: ' . $e->getMessage());
            $this->ensureColumn(
                'iot_dashboard_schemas',
                'access_token',
                "ALTER TABLE `iot_dashboard_schemas`
                 ADD COLUMN `access_token` VARCHAR(1024) NOT NULL DEFAULT '' AFTER `user_id`"
            );
            try {
                $saved = (bool) $this->db->query($sql, $params);
            } catch (\Throwable $e2) {
                log_message('error', 'IoT saveGeneratedSchema retry failed: ' . $e2->getMessage());
                return array('success' => false, 'error' => $e2->getMessage());
            }
        }

        $this->ensureAccessTokenColumnWidth('iot_dashboard_schemas', 'access_token', 1024);

        if ($saved && $accessToken !== '') {
            try {
                $this->saveTokenSchema($accessToken, $schema, $version, $now);
            } catch (\Throwable $e) {
                log_message('error', 'IoT saveTokenSchema failed: ' . $e->getMessage());
            }
        }

        return array('success' => $saved);
    }

    /**
     * Mirror schema into the token-keyed table used by v8/iot_api_creation.php.
     */
    private function saveTokenSchema(string $accessToken, array $schema, string $version, string $now): void
    {
        $hash       = hash('sha256', $accessToken);
        $schemaJson = json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $sql = "
            INSERT INTO iot_dashboard_token_schemas
                (access_token_hash, schema_json, schema_version, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                schema_json    = VALUES(schema_json),
                schema_version = VALUES(schema_version),
                updated_at     = VALUES(updated_at)
        ";

        $this->db->query($sql, array($hash, $schemaJson, $version, $now, $now));
    }

    /**
     * Profile access token — always from efactorproduct (devices on screen first).
     */
    public function getSavedAccessToken(int $userId, bool $isAdmin = false, array $devices = array()): string
    {
        return $this->resolveProfileAccessToken($userId, $isAdmin, $devices);
    }

    /**
     * Resolve token from displayed devices, then efactorproduct for this profile.
     */
    public function resolveProfileAccessToken(int $userId, bool $isAdmin = false, array $devices = array()): string
    {
        $token = $this->pickAccessTokenFromDevices($devices);
        if ($token !== '') {
            return $token;
        }

        $token = $this->fetchAccessTokenFromEfactorproduct($userId, $isAdmin);
        if ($token !== '') {
            return $token;
        }

        $token = $this->fetchAccessTokenViaUserPhone($userId);
        if ($token !== '') {
            return $token;
        }

        $token = $this->fetchAccessTokenFromUsers($userId);
        if ($token !== '') {
            return $token;
        }

        return $this->fetchAccessTokenFromSchemaTable($userId);
    }

    /**
     * Session JWT from users table — canonical token for onboarding APIs.
     */
    private function fetchAccessTokenFromUsers(int $userId): string
    {
        return $this->fetchAccessTokenFromUsersRaw($userId);
    }

    /**
     * Read users.access_token without JWT expiry filtering (legacy mobile tokens).
     */
    private function fetchAccessTokenFromUsersRaw(int $userId): string
    {
        if ($userId <= 0) {
            return '';
        }

        try {
            $row = $this->db->table('users')
                ->select('access_token')
                ->where('id', $userId)
                ->get()
                ->getRowArray();

            $token = trim((string) ($row['access_token'] ?? ''));
            if ($token !== '' && !$this->isPlaceholderToken($token)) {
                return $token;
            }
        } catch (\Throwable $e) {
            log_message('error', 'IoT fetchAccessTokenFromUsersRaw: ' . $e->getMessage());
        }

        return '';
    }

    /**
     * Token to bind new devices — prefer tokens already on this user's products.
     */
    public function resolveDeviceBindingToken(int $userId, bool $isAdmin = false, array $devices = array()): string
    {
        if ($devices === array() && $userId > 0) {
            $devices = $this->getDevicesForUser($userId, $isAdmin);
        }

        // Legacy v8 check_device / add_wifi_node authenticate against users.access_token.
        $fromUsers = $this->fetchAccessTokenFromUsersRaw($userId);
        if ($fromUsers !== '') {
            return $fromUsers;
        }

        $fromDevices = $this->pickAccessTokenFromDevices($devices, false);
        if ($fromDevices !== '') {
            return $fromDevices;
        }

        return $this->resolveProfileAccessToken($userId, $isAdmin, $devices);
    }

    /**
     * Prefer live users.access_token for QR onboarding; fall back to profile token chain.
     */
    public function resolveOnboardingAccessToken(int $userId, bool $isAdmin = false, array $devices = array()): string
    {
        return $this->resolveDeviceBindingToken($userId, $isAdmin, $devices);
    }

    /**
     * Normalize QR payloads (JSON, URLs, socket_ prefix) to a hardware node id.
     */
    public function normalizeScannedNodeId(string $raw): string
    {
        $value = trim($raw);
        $value = trim($value, " \t\n\r\0\x0B\"'");
        if ($value === '') {
            return '';
        }

        // Some scanners wrap the payload in quotes or encode spaces.
        if (strpos($value, '%') !== false) {
            $decoded = rawurldecode($value);
            if (is_string($decoded) && $decoded !== '') {
                $value = trim($decoded);
            }
        }

        if (isset($value[0]) && $value[0] === '{') {
            $parsed = json_decode($value, true);
            if (is_array($parsed)) {
                foreach (array('node_id', 'nodeId', 'NodeID', 'NODE_ID', 'id', 'device_id', 'deviceId') as $key) {
                    if (!empty($parsed[$key])) {
                        $value = trim((string) $parsed[$key]);
                        break;
                    }
                }
            }
        }

        if (preg_match('/^https?:\/\//i', $value)) {
            $parts = parse_url($value);
            if (!empty($parts['query'])) {
                parse_str($parts['query'], $query);
                foreach (array('node_id', 'nodeId', 'id') as $key) {
                    if (!empty($query[$key])) {
                        $value = trim((string) $query[$key]);
                        break;
                    }
                }
            }
            if ($value !== '' && preg_match('/^https?:\/\//i', $value) && !empty($parts['path'])) {
                $pathParts = array_values(array_filter(explode('/', (string) $parts['path'])));
                if ($pathParts !== array()) {
                    $value = trim((string) end($pathParts));
                }
            }
        }

        if (preg_match('/(?:^|\b)UID\s*:\s*([A-Za-z0-9_-]{16,64})/i', $value, $matches)) {
            return trim((string) $matches[1]);
        }

        if (preg_match('/(?:node_id|nodeId|node)\s*[:=]\s*([A-Za-z0-9_-]{16,64})/i', $value, $matches)) {
            return trim((string) $matches[1]);
        }

        if (preg_match('/\b([A-Fa-f0-9]{20,64})\b/', $value, $matches)) {
            return trim((string) $matches[1]);
        }

        if (stripos($value, 'socket_') === 0) {
            $value = substr($value, 7);
        }

        return trim(preg_replace('/[^A-Za-z0-9_-]/', '', $value));
    }

    /**
     * Pull node_id from JSON/post payloads used by web + Flutter clients.
     *
     * @param array<string, mixed> $payload
     */
    public function extractNodeIdFromPayload(array $payload): string
    {
        foreach (array('node_id', 'nodeId', 'NodeID', 'NODE_ID', 'id', 'device_id', 'deviceId') as $key) {
            if (!isset($payload[$key])) {
                continue;
            }
            $value = trim((string) $payload[$key]);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * Verify an unclaimed hardware node before binding (replaces broken v8 check_device proxy).
     *
     * @return array<string, mixed>
     */
    public function checkDeviceNode(int $userId, string $nodeId, string $latitude = '', string $longitude = '', bool $isAdmin = false): array
    {
        if ($userId <= 0) {
            return array('success' => false, 'message' => 'Not signed in.');
        }

        // Keep original QR value too — old app matches node_id exactly (incl. socket_).
        $rawNodeId = trim($nodeId);
        $nodeId = $this->normalizeScannedNodeId($nodeId);
        if ($nodeId === '' && $rawNodeId === '') {
            return array('success' => false, 'message' => 'node_id is required.');
        }
        if ($nodeId === '') {
            $nodeId = $rawNodeId;
        }

        $devices = $this->getDevicesForUser($userId, $isAdmin);
        $accessToken = $this->resolveDeviceBindingToken($userId, $isAdmin, $devices);

        try {
            $row = $this->findProductRowByNodeId($rawNodeId !== '' ? $rawNodeId : $nodeId);
            if ((!is_array($row) || $row === array()) && $rawNodeId !== '' && $rawNodeId !== $nodeId) {
                $row = $this->findProductRowByNodeId($nodeId);
            }
        } catch (\Throwable $e) {
            log_message('error', 'IoT checkDeviceNode lookup failed: ' . $e->getMessage());
            return array('success' => false, 'message' => 'Could not verify device.');
        }

        if (!is_array($row) || $row === array()) {
            // Match v8/api.php check_device wording so app clients stay consistent.
            return array(
                'success'       => false,
                'status'        => 'failure',
                'message'       => 'Device Not Found',
                'error_code'    => '101100',
                'description'   => 'Device Not Found',
            );
        }

        $deviceToken = trim((string) ($row['access_token'] ?? ''));
        $ownerId = (int) ($row['user_id'] ?? 0);
        $isUnclaimed = ($deviceToken === ''
            || strtoupper($deviceToken) === 'NULL'
            || $this->isPlaceholderToken($deviceToken)
            || $ownerId <= 0);

        $resolvedNodeId = trim((string) ($row['node_id'] ?? $nodeId));
        $prodCategory = (string) ($row['prod_category'] ?? '');

        // Already owned by this logged-in user — block re-add (matches legacy v8 Already Added).
        if (!$isUnclaimed && $ownerId === $userId) {
            return array(
                'success'     => false,
                'status'      => 'failure',
                'message'     => 'Already Added',
                'error_code'  => '101005',
                'description' => 'Already Added',
                'prod_category' => $prodCategory,
                'node_id'     => $resolvedNodeId,
            );
        }

        if (!$isUnclaimed) {
            if ($accessToken !== '' && $deviceToken === $accessToken) {
                return array(
                    'success'     => false,
                    'status'      => 'failure',
                    'message'     => 'Already Added',
                    'error_code'  => '101005',
                    'description' => 'Already Added',
                );
            }

            // Same wording as legacy v8 check_device when device token is already bound.
            return array(
                'success'     => false,
                'status'      => 'failure',
                'message'     => 'Do not have permission to do that',
                'error_code'  => '101005',
                'description' => 'Do not have permission to do that',
            );
        }

        $update = array();
        if ($latitude !== '') {
            $update['check_latitude'] = $latitude;
        }
        if ($longitude !== '') {
            $update['check_longitude'] = $longitude;
        }
        if ($update !== array()) {
            $this->db->table('efactorproduct')->where('node_id', $resolvedNodeId)->update($update);
        }

        // Legacy clients treat presence of prod_category as success.
        return array(
            'success'       => true,
            'status'        => 'success',
            'message'       => 'Device verified.',
            'prod_category' => $prodCategory,
            'node_id'       => $resolvedNodeId,
        );
    }

    /**
     * Bind a verified WiFi node to the logged-in user (replaces broken v8 add_wifi_node proxy).
     *
     * @return array<string, mixed>
     */
    public function addWifiNodeToAccount(int $userId, string $nodeId, string $latitude = '', string $longitude = '', bool $isAdmin = false): array
    {
        if ($userId <= 0) {
            return array('success' => false, 'message' => 'Not signed in.');
        }

        $rawNodeId = trim($nodeId);
        $nodeId = $this->normalizeScannedNodeId($nodeId);
        if ($nodeId === '' && $rawNodeId === '') {
            return array('success' => false, 'message' => 'node_id is required.');
        }
        if ($nodeId === '') {
            $nodeId = $rawNodeId;
        }

        try {
            $userRow = $this->db->table('users')->where('id', $userId)->get()->getRowArray();
            if (!is_array($userRow) || $userRow === array()) {
                return array('success' => false, 'message' => 'User profile not found.');
            }

            $devices = $this->getDevicesForUser($userId, $isAdmin);
            // Prefer users.access_token like legacy v8 add_wifi_node (header token = users row).
            $accessToken = trim((string) ($userRow['access_token'] ?? ''));
            if ($accessToken === '' || $this->isPlaceholderToken($accessToken)) {
                $accessToken = $this->resolveDeviceBindingToken($userId, $isAdmin, $devices);
            }
            if ($accessToken === '' || $this->isPlaceholderToken($accessToken)) {
                return array(
                    'success' => false,
                    'message' => 'No access token on your profile. Open IoT Dashboard once or contact support.',
                );
            }

            $deviceRow = $this->findProductRowByNodeId($rawNodeId !== '' ? $rawNodeId : $nodeId);
            if ((!is_array($deviceRow) || $deviceRow === array()) && $rawNodeId !== '' && $rawNodeId !== $nodeId) {
                $deviceRow = $this->findProductRowByNodeId($nodeId);
            }
            if (!is_array($deviceRow) || $deviceRow === array()) {
                return array(
                    'success' => false,
                    'status' => 'failure',
                    'message' => 'Device Not Found',
                    'error_code' => '101100',
                    'description' => 'Device Not Found',
                );
            }

            $resolvedNodeId = trim((string) ($deviceRow['node_id'] ?? $nodeId));
            $deviceToken = trim((string) ($deviceRow['access_token'] ?? ''));
            $ownerId = (int) ($deviceRow['user_id'] ?? 0);
            $isUnclaimed = ($deviceToken === ''
                || strtoupper($deviceToken) === 'NULL'
                || $this->isPlaceholderToken($deviceToken)
                || $ownerId <= 0);

            if (!$isUnclaimed && $ownerId === $userId) {
                return array(
                    'success' => false,
                    'status'  => 'failure',
                    'message' => 'Already Added',
                    'error_code' => '101005',
                    'description' => 'Already Added',
                    'node_id' => $resolvedNodeId,
                );
            }

            if (!$isUnclaimed && $deviceToken === $accessToken) {
                return array(
                    'success' => false,
                    'status'  => 'failure',
                    'message' => 'Already Added',
                    'error_code' => '101005',
                    'description' => 'Already Added',
                    'node_id' => $resolvedNodeId,
                );
            }

            if (!$isUnclaimed) {
                return array(
                    'success' => false,
                    'status' => 'failure',
                    'message' => 'Do not have permission to do that',
                    'error_code' => '101005',
                    'description' => 'Do not have permission to do that',
                );
            }

            $deviceType = (string) ($deviceRow['device_type'] ?? 'device');
            $modelNumber = (string) ($deviceRow['model_number'] ?? '');
            $requestId = (string) random_int(100000, 999999);
            $dt = date('Y-m-d H:i:s');
            // Match legacy v8 naming: deviceType_segments for long node ids.
            $deviceName = $this->buildOnboardingDeviceName($resolvedNodeId, $deviceType);

            $update = array(
                'access_token'       => $accessToken,
                'user_id'            => $userId,
                'mob_device_token'   => (string) ($userRow['mob_device_token'] ?? ''),
                'name'               => $deviceName,
                'time'               => $dt,
                'current_devicetype' => $deviceName,
                'phone'              => (string) ($userRow['phone'] ?? ''),
                'email'              => (string) ($userRow['email'] ?? ''),
                'request_id'         => $requestId,
            );
            if ($latitude !== '') {
                $update['check_latitude'] = $latitude;
            }
            if ($longitude !== '') {
                $update['check_longitude'] = $longitude;
            }

            $this->db->table('efactorproduct')->where('node_id', $resolvedNodeId)->update($update);

            if ($modelNumber !== '' && $modelNumber !== 'EFDEFLT V1.0') {
                $this->updateModelTableRow($modelNumber, $resolvedNodeId, $update);
            }

            // Re-read immediately so refreshAfter/get_iot_devices clients can verify the bind.
            $freshDevices = $this->getDevicesWithLiveStatus($userId, $isAdmin, $accessToken);
            $plainNodeId = preg_replace('/^socket_/i', '', $resolvedNodeId);
            $found = false;
            foreach ($freshDevices as $device) {
                if (!is_array($device)) {
                    continue;
                }
                $candidate = trim((string) ($device['node_id'] ?? ''));
                $candidatePlain = preg_replace('/^socket_/i', '', $candidate);
                if ($candidate === $resolvedNodeId
                    || $candidate === $nodeId
                    || $candidate === $rawNodeId
                    || ($plainNodeId !== '' && strcasecmp($candidatePlain, $plainNodeId) === 0)
                ) {
                    $found = true;
                    break;
                }
            }

            return array(
                'success' => true,
                'message' => 'Device added successfully.',
                'node_id' => $resolvedNodeId,
                'node_id_plain' => $plainNodeId,
                'node_id_aliases' => array_values(array_unique(array_filter(array(
                    $resolvedNodeId,
                    $plainNodeId,
                    $plainNodeId !== '' ? ('socket_' . $plainNodeId) : '',
                    $rawNodeId,
                    $nodeId,
                )))),
                'visible' => $found,
                'devices' => $freshDevices,
                'total' => count($freshDevices),
                'status'  => 'success',
            );
        } catch (\Throwable $e) {
            log_message('error', 'IoT addWifiNodeToAccount failed: ' . $e->getMessage());
            return array('success' => false, 'message' => 'Could not add device: ' . $e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findProductRowByNodeId(string $nodeId): ?array
    {
        $raw = trim($nodeId);
        // Strip accidental quotes/whitespace/newlines from QR payloads.
        $raw = trim($raw, " \t\n\r\0\x0B\"'");
        $normalized = $this->normalizeScannedNodeId($raw);
        if ($normalized === '' && $raw === '') {
            return null;
        }

        $plain = $normalized !== '' ? $normalized : preg_replace('/^socket_/i', '', $raw);
        $plain = trim((string) $plain);

        $candidates = array();
        foreach (array($raw, $normalized, $plain, 'socket_' . $plain, 'SOCKET_' . $plain, 'Socket_' . $plain) as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate !== '') {
                $candidates[] = $candidate;
            }
        }
        $candidates = array_values(array_unique($candidates));

        // 1) Exact match (legacy v8 behavior).
        foreach ($candidates as $candidate) {
            $row = $this->db->table('efactorproduct')
                ->where('node_id', $candidate)
                ->orderBy('id', 'DESC')
                ->get()
                ->getRowArray();
            if (is_array($row) && $row !== array()) {
                return $row;
            }
        }

        // 2) Case-insensitive exact match.
        foreach ($candidates as $candidate) {
            try {
                $row = $this->db->query(
                    'SELECT * FROM efactorproduct WHERE LOWER(TRIM(node_id)) = LOWER(?) ORDER BY id DESC LIMIT 1',
                    array($candidate)
                )->getRowArray();
                if (is_array($row) && $row !== array()) {
                    return $row;
                }
            } catch (\Throwable $e) {
                // continue
            }
        }

        // 3) Match ignoring socket_ prefix differences.
        if ($plain !== '' && strlen($plain) >= 4) {
            try {
                $row = $this->db->query(
                    "SELECT * FROM efactorproduct
                     WHERE LOWER(TRIM(REPLACE(REPLACE(node_id, 'socket_', ''), 'SOCKET_', ''))) = LOWER(?)
                     ORDER BY id DESC LIMIT 1",
                    array($plain)
                )->getRowArray();
                if (is_array($row) && $row !== array()) {
                    return $row;
                }
            } catch (\Throwable $e) {
                // continue
            }

            // 4) Suffix match for long hardware ids vs short QR fragments.
            try {
                $row = $this->db->query(
                    'SELECT * FROM efactorproduct
                     WHERE node_id LIKE ?
                     ORDER BY id DESC LIMIT 1',
                    array('%' . $plain)
                )->getRowArray();
                if (is_array($row) && $row !== array()) {
                    return $row;
                }
            } catch (\Throwable $e) {
                // continue
            }
        }

        return null;
    }

    private function buildOnboardingDeviceName(string $nodeId, string $deviceType): string
    {
        if (strlen($nodeId) >= 30) {
            $segment9 = substr($nodeId, 16, 2);
            $segment13 = substr($nodeId, 24, 2);
            $segment14 = substr($nodeId, 26, 2);
            $segment15 = substr($nodeId, 28, 2);

            return $deviceType . '_' . $segment9 . $segment13 . $segment14 . $segment15;
        }

        return $deviceType;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function updateModelTableRow(string $modelNumber, string $nodeId, array $fields): void
    {
        if (!preg_match('/^[A-Za-z0-9 _.-]+$/', $modelNumber)) {
            return;
        }

        try {
            if (!$this->db->tableExists($modelNumber)) {
                return;
            }
            $this->db->table($modelNumber)->where('node_id', $nodeId)->update($fields);
        } catch (\Throwable $e) {
            log_message('error', 'IoT updateModelTableRow failed: ' . $e->getMessage());
        }
    }

    private function isJwtExpired(string $token): bool
    {
        $parts = explode('.', $token);
        if (count($parts) < 2) {
            return false;
        }

        $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
        if (!is_array($payload) || empty($payload['exp'])) {
            return false;
        }

        return (int) $payload['exp'] < time();
    }

    /**
     * Toggle device power using the IoT API with a server-resolved session token.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function toggleDevicePower(int $userId, array $body, bool $isAdmin = false): array
    {
        $rawNodeId = trim((string) ($body['node_id'] ?? ''));
        $nodeId = $this->normalizeScannedNodeId($rawNodeId);
        if ($nodeId === '' && $rawNodeId === '') {
            return array('success' => false, 'message' => 'node_id is required.');
        }
        if ($nodeId === '') {
            $nodeId = $rawNodeId;
        }

        $devices = $this->getDevicesForUser($userId, $isAdmin);
        $token = $this->resolveDeviceBindingToken($userId, $isAdmin, $devices);
        if ($token === '') {
            $token = $this->fetchAccessTokenFromUsersRaw($userId);
        }
        if ($token === '') {
            return array('success' => false, 'message' => 'No access token on profile. Sign in again.');
        }

        $row = $this->findProductRowByNodeId($rawNodeId !== '' ? $rawNodeId : $nodeId);
        $resolvedNodeId = is_array($row) ? trim((string) ($row['node_id'] ?? $nodeId)) : $nodeId;

        $payload = array('node_id' => $resolvedNodeId !== '' ? $resolvedNodeId : $nodeId);
        if (array_key_exists('power', $body)) {
            $payload['power'] = $body['power'];
        }
        if (isset($body['command']) && trim((string) $body['command']) !== '') {
            $payload['command'] = (string) $body['command'];
        } elseif (!array_key_exists('power', $body)) {
            $payload['command'] = 'toggle_power';
        }

        $url = rtrim($this->getPublicApiBaseUrl(), '/')
            . '?action=device_power_toggle';
        // Token goes in Authorization header only — never in the URL.
        $result = $this->httpPostJson($url, $payload, $token);

        if (!isset($result['success'])) {
            if (isset($result['power']) || (($result['status'] ?? '') === 'success')) {
                $result['success'] = true;
            }
        }

        if (empty($result['message']) && !empty($result['description'])) {
            $result['message'] = (string) $result['description'];
        }

        // Ensure response always reflects power (not connectivity).
        if (!empty($result['success']) && !array_key_exists('power', $result) && array_key_exists('power', $payload)) {
            $result['power'] = $payload['power'];
        }
        if (!isset($result['node_id']) || trim((string) $result['node_id']) === '') {
            $result['node_id'] = $resolvedNodeId;
        }

        // Clients must treat HTTP 202 + success as accepted (do not roll back optimistic UI).
        // Final hardware state comes from MQTT / WebSocket / getAllNodesStatus.
        if (!empty($result['success'])) {
            $result['accepted'] = true;
            if (!isset($result['status']) || trim((string) $result['status']) === '') {
                $result['status'] = 'accepted';
            }
        }

        return $result;
    }

    /**
     * @param array<int, array<string, mixed>> $devices
     */
    private function pickAccessTokenFromDevices(array $devices, bool $skipExpired = true): string
    {
        $counts = array();
        foreach ($devices as $device) {
            if (!is_array($device)) {
                continue;
            }
            $token = trim((string) ($device['access_token'] ?? ''));
            if ($token === '' || strtoupper($token) === 'NULL' || $this->isPlaceholderToken($token)) {
                continue;
            }
            if ($skipExpired && $this->isJwtExpired($token)) {
                continue;
            }
            $counts[$token] = ($counts[$token] ?? 0) + 1;
        }

        if ($counts === array()) {
            return '';
        }

        arsort($counts);

        return (string) array_key_first($counts);
    }

    /**
     * Read the newest non-empty access_token row from efactorproduct.
     */
    private function fetchAccessTokenFromEfactorproduct(int $userId, bool $isAdmin = false): string
    {
        unset($isAdmin);
        if ($userId <= 0) {
            return '';
        }

        try {
            $sql = "
                SELECT access_token
                FROM efactorproduct
                WHERE access_token IS NOT NULL
                  AND TRIM(access_token) != ''
                  AND UPPER(TRIM(access_token)) NOT IN ('NULL', 'UNDEFINED')
                  AND CAST(user_id AS CHAR) = ?
            ";
            $params = array((string) $userId);
            $sql .= ' ORDER BY id DESC';

            $rows = $params === array()
                ? $this->db->query($sql)->getResultArray()
                : $this->db->query($sql, $params)->getResultArray();

            foreach ($rows as $row) {
                $token = trim((string) ($row['access_token'] ?? ''));
                if ($token !== '' && !$this->isPlaceholderToken($token) && !$this->isJwtExpired($token)) {
                    return $token;
                }
            }
        } catch (\Throwable $e) {
            log_message('error', 'IoT fetchAccessTokenFromEfactorproduct: ' . $e->getMessage());
        }

        return '';
    }

    /**
     * Match efactorproduct rows by profile phone when user_id rows have no token.
     */
    private function fetchAccessTokenViaUserPhone(int $userId): string
    {
        if ($userId <= 0) {
            return '';
        }

        try {
            $phoneMatch = '';
            if ($this->db->fieldExists('phone', 'users') && $this->db->fieldExists('phone', 'efactorproduct')) {
                $phoneMatch = " OR (u.phone IS NOT NULL AND u.phone != '' AND p.phone = u.phone)";
            }

            $rows = $this->db->query("
                SELECT p.access_token
                FROM efactorproduct p
                INNER JOIN users u ON u.id = ?
                WHERE p.access_token IS NOT NULL
                  AND TRIM(p.access_token) != ''
                  AND UPPER(TRIM(p.access_token)) NOT IN ('NULL', 'UNDEFINED')
                  AND (
                        p.user_id = u.id
                        $phoneMatch
                  )
                ORDER BY p.id DESC
            ", array($userId))->getResultArray();

            foreach ($rows as $row) {
                $token = trim((string) ($row['access_token'] ?? ''));
                if ($token !== '' && !$this->isPlaceholderToken($token) && !$this->isJwtExpired($token)) {
                    return $token;
                }
            }
        } catch (\Throwable $e) {
            log_message('error', 'IoT fetchAccessTokenViaUserPhone: ' . $e->getMessage());
        }

        return '';
    }

    /**
     * Last saved dashboard schema token for this profile.
     */
    private function fetchAccessTokenFromSchemaTable(int $userId): string
    {
        if ($userId <= 0) {
            return '';
        }

        try {
            if (!$this->dbColumnExists('iot_dashboard_schemas', 'access_token')) {
                return '';
            }

            $row = $this->db->table('iot_dashboard_schemas')
                ->select('access_token')
                ->where('user_id', $userId)
                ->get()
                ->getRowArray();

            $token = trim((string) ($row['access_token'] ?? ''));
            if ($token !== '' && !$this->isPlaceholderToken($token)) {
                return $token;
            }
        } catch (\Throwable $e) {
            log_message('error', 'IoT fetchAccessTokenFromSchemaTable: ' . $e->getMessage());
        }

        return '';
    }

    /**
     * Public v8 device API (check_device, add_wifi_node).
     */
    public function getV8DeviceApiBaseUrl(): string
    {
        $envUrl = trim((string) (getenv('V8_DEVICE_API_URL') ?: ''));
        if ($envUrl !== '') {
            return rtrim($envUrl, '/');
        }

        $docRoot = rtrim(str_replace('\\', '/', (string) ($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
        // check_device, add_wifi_node, remove_node are handled by iot_api_creation.php.
        if ($docRoot !== '' && is_file($docRoot . '/v8/iot_api_creation.php')) {
            return rtrim(base_url('v8/iot_api_creation.php'), '/');
        }
        if ($docRoot !== '' && is_file($docRoot . '/v8/api.php')) {
            return rtrim(base_url('v8/api.php'), '/');
        }
        if ($docRoot !== '' && is_file($docRoot . '/api.php')) {
            return rtrim(base_url('api.php'), '/');
        }

        return 'https://efactor.tech/v8/iot_api_creation.php';
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function proxyV8DeviceApi(string $action, array $payload = array(), string $accessToken = '', string $nodeId = ''): array
    {
        $baseUrl = rtrim($this->getV8DeviceApiBaseUrl(), '/');
        $accessToken = trim($accessToken);

        if ($action === 'check_device') {
            // Token goes in Authorization header only — never in the URL.
            $url = $baseUrl . '?action=check_device';
            if ($nodeId !== '' && empty($payload['node_id'])) {
                $payload['node_id'] = $nodeId;
            }
            // Keep node_id, latitude, longitude in the body; strip any stale access_token from body.
            unset($payload['access_token']);

            return $this->httpPostJson($url, $payload, $accessToken);
        }

        if ($action === 'add_wifi_node') {
            $nodeId = trim($nodeId !== '' ? $nodeId : (string) ($payload['node_id'] ?? ''));
            if ($nodeId === '') {
                return array('success' => false, 'message' => 'node_id is required.');
            }

            // node_id stays as a query param per API contract; token goes in Authorization header only.
            $url = $baseUrl . '?action=add_wifi_node&node_id=' . rawurlencode($nodeId);
            $payload['node_id'] = $nodeId;
            // Strip any stale access_token, latitude, longitude from URL — they stay in the body.
            unset($payload['access_token']);

            return $this->httpPostJson($url, $payload, $accessToken);
        }

        if ($action === 'remove_node') {
            $nodeId = trim($nodeId !== '' ? $nodeId : (string) ($payload['node_id'] ?? ''));
            if ($nodeId === '') {
                return array('success' => false, 'message' => 'node_id is required.');
            }

            return $this->removeDeviceNode($nodeId, $accessToken);
        }

        return array('success' => false, 'message' => 'Unknown v8 action.');
    }

    /**
     * Remove a device via v8/iot_api_creation.php?action=remove_node.
     *
     * @return array<string, mixed>
     */
    public function removeDeviceNode(string $nodeId, string $accessToken): array
    {
        $nodeId = trim($nodeId);
        $accessToken = trim($accessToken);
        if ($nodeId === '') {
            return array('success' => false, 'message' => 'node_id is required.');
        }
        if ($accessToken === '') {
            return array('success' => false, 'message' => 'access_token is required.');
        }

        $baseUrl = rtrim($this->getV8DeviceApiBaseUrl(), '/');
        // Token goes in Authorization header only — node_id, operation go in the JSON body.
        // access_token, node_id, operation must NOT appear in the URL.
        $url = $baseUrl . '?action=remove_node';

        $payload = array(
            'node_id' => $nodeId,
        );

        try {
            if (class_exists('\Config\Services')) {
                $client = \Config\Services::curlrequest();
                $response = $client->post($url, array(
                    'headers' => array(
                        'Accept'         => 'application/json',
                        'Content-Type'   => 'application/json',
                        'Authorization'  => 'Bearer ' . $accessToken,
                    ),
                    'body' => json_encode($payload),
                    'timeout' => 45,
                    'http_errors' => false,
                ));
                $status = (int) $response->getStatusCode();
                $raw = (string) $response->getBody();
                $body = json_decode($raw, true);
                if (is_array($body)) {
                    if (!isset($body['success'])) {
                        $body['success'] = ($status >= 200 && $status < 300)
                            && (!isset($body['status']) || strtolower((string) $body['status']) !== 'failure');
                    }
                    $body['node_id'] = $nodeId;
                    return $body;
                }
                if ($status >= 200 && $status < 300) {
                    return array(
                        'success' => true,
                        'message' => 'Device removed successfully.',
                        'node_id' => $nodeId,
                        'raw' => $raw,
                    );
                }

                return array(
                    'success' => false,
                    'message' => 'Remove device request failed (' . $status . ').',
                    'node_id' => $nodeId,
                    'raw' => $raw,
                );
            }
        } catch (\Throwable $e) {
            log_message('error', 'removeDeviceNode curl failed: ' . $e->getMessage());
        }

        $fallback = $this->httpPostJson($url, $payload, $accessToken);
        if (!isset($fallback['success'])) {
            $fallback['success'] = !isset($fallback['status']) || strtolower((string) $fallback['status']) !== 'failure';
        }
        $fallback['node_id'] = $nodeId;
        return $fallback;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function httpPostJson(string $url, array $payload, string $accessToken = ''): array
    {
        $headers = array(
            'Content-Type: application/json',
            'Accept: application/json',
        );
        if ($accessToken !== '') {
            // Token goes in Authorization header only — never in X-IOT-Access-Token or access_token headers.
            $headers[] = 'Authorization: Bearer ' . $accessToken;
        }

        $context = stream_context_create(array(
            'http' => array(
                'method'  => 'POST',
                'header'  => implode("\r\n", $headers) . "\r\n",
                'content' => $payload !== array() ? json_encode($payload) : '{}',
                'timeout' => 30,
                'ignore_errors' => true,
            ),
            'ssl' => array(
                'verify_peer'      => true,
                'verify_peer_name' => true,
            ),
        ));

        $raw = @file_get_contents($url, false, $context);
        if ($raw === false || $raw === '') {
            return array('success' => false, 'message' => 'Could not reach device API.', 'url' => $url);
        }

        $body = json_decode($raw, true);
        if (!is_array($body)) {
            return array('success' => false, 'message' => 'Invalid device API response.', 'raw' => $raw, 'url' => $url);
        }

        return $body;
    }

    /**
     * Resolve public IoT API script URL (root or /v8/ on different servers).
     */
    public function getPublicApiBaseUrl(): string
    {
        $envUrl = trim((string) (getenv('IOT_API_URL') ?: ''));
        if ($envUrl !== '') {
            return $this->normalizeIotApiEndpoint($envUrl);
        }

        $docRoot = rtrim(str_replace('\\', '/', (string) ($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
        if ($docRoot !== '' && is_file($docRoot . '/iot_api_creation.php')) {
            return $this->normalizeIotApiEndpoint(base_url('iot_api_creation.php'));
        }
        if ($docRoot !== '' && is_file($docRoot . '/v8/iot_api_creation.php')) {
            return $this->normalizeIotApiEndpoint(base_url('v8/iot_api_creation.php'));
        }

        return 'https://efactor.tech/v8/iot_api_creation.php';
    }

    /**
     * Prevent .../api_creation.php/v8/iot_api_creation.php when App.baseURL is mis-set.
     */
    private function normalizeIotApiEndpoint(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return 'https://efactor.tech/v8/iot_api_creation.php';
        }

        $url = preg_replace(
            '#/(?:v8/)?api_creation\.php/+(?:v8/)?iot_api_creation\.php#i',
            '/v8/iot_api_creation.php',
            $url
        ) ?? $url;
        $url = preg_replace(
            '#/(?:v8/)?iot_api_creation\.php/+(?:v8/)?iot_api_creation\.php#i',
            '/v8/iot_api_creation.php',
            $url
        ) ?? $url;

        // If env pointed at schema API by mistake, rewrite to IoT script.
        if (preg_match('#api_creation\.php#i', $url) && !preg_match('#iot_api_creation\.php#i', $url)) {
            $url = preg_replace('#api_creation\.php#i', 'iot_api_creation.php', $url) ?? $url;
        }

        $parts = parse_url($url);
        if (!empty($parts['scheme']) && !empty($parts['host'])) {
            $path = (string) ($parts['path'] ?? '');
            if ($path === '' || stripos($path, 'iot_api_creation.php') === false) {
                $path = '/v8/iot_api_creation.php';
            }
            $port = isset($parts['port']) ? (':' . (int) $parts['port']) : '';

            return rtrim($parts['scheme'] . '://' . $parts['host'] . $port . $path, '/');
        }

        return rtrim($url, '/');
    }

    /**
     * Human-readable token source for dashboard UI.
     */
    public function describeAccessTokenSource(int $userId, bool $isAdmin = false, array $devices = array(), string $token = ''): string
    {
        if ($token === '') {
            return '';
        }
        if ($this->pickAccessTokenFromDevices($devices) === $token) {
            return 'efactorproduct';
        }
        if ($this->fetchAccessTokenFromEfactorproduct($userId, $isAdmin) === $token) {
            return 'efactorproduct';
        }
        if ($this->fetchAccessTokenViaUserPhone($userId) === $token) {
            return 'efactorproduct.phone';
        }
        if ($this->fetchAccessTokenFromUsers($userId) === $token) {
            return 'users.access_token';
        }
        if ($this->fetchAccessTokenFromSchemaTable($userId) === $token) {
            return 'iot_dashboard_schemas';
        }

        return 'unknown';
    }

    /**
     * Fetch saved IoT SDUI schema from the public IoT API for the logged-in user.
     */
    public function fetchRemoteIotSchema(int $userId): array
    {
        // Always ensure a local default schema exists for new users (0 devices OK).
        // This removes the need to visit IoT Dashboard and click "Skema Generate".
        $ensured = $this->ensureSchemaForUser($userId, false);
        $token = (string) ($ensured['access_token'] ?? '');
        $localSchema = is_array($ensured['schema'] ?? null) ? $ensured['schema'] : array();
        $baseUrl = rtrim($this->getPublicApiBaseUrl(), '/');

        if ($token === '') {
            if ($localSchema !== array()) {
                return array(
                    'success' => true,
                    'schema' => $localSchema,
                    'schema_version' => (string) ($localSchema['schemaVersion'] ?? '2.3.2'),
                    'source' => 'local',
                    'created' => !empty($ensured['created']),
                    'message' => 'Serving local IoT schema (no access token yet).',
                    'iotApiUrl' => $baseUrl,
                );
            }

            return array(
                'success' => false,
                'message' => 'No access token on this profile and no IoT schema could be created.',
                'iotApiUrl' => $baseUrl,
            );
        }

        // Prefer remote get_iot_schema (also auto-creates/saves by token) so Flutter token lookup matches.
        $url = $baseUrl . '?action=get_iot_schema';
        $body = $this->httpGetJson($url, $token);
        if (is_array($body) && !empty($body['success']) && !empty($body['schema']) && is_array($body['schema'])) {
            $body['iotApiUrl'] = $baseUrl;
            $body['source'] = 'remote';
            $body['created'] = !empty($ensured['created']) || !empty($body['regenerated']);
            return $body;
        }

        if ($localSchema !== array()) {
            return array(
                'success' => true,
                'schema' => $localSchema,
                'schema_version' => (string) ($localSchema['schemaVersion'] ?? '2.3.2'),
                'source' => 'local',
                'created' => !empty($ensured['created']),
                'iotApiUrl' => $baseUrl,
                'message' => is_array($body) ? (string) ($body['message'] ?? 'Remote schema unavailable; serving local.') : 'Remote schema unavailable; serving local.',
            );
        }

        if ($body === null) {
            return array(
                'success' => false,
                'message' => 'Could not reach IoT API at ' . $baseUrl,
                'iotApiUrl' => $baseUrl,
            );
        }

        $body['iotApiUrl'] = $baseUrl;
        return $body;
    }

    /**
     * Fetch IoT SDUI schema for App Home Page studio — always includes hydrated devices.
     */
    public function fetchRemoteIotSchemaForStudio(int $userId): array
    {
        $payload = $this->fetchRemoteIotSchema($userId);
        if (empty($payload['success']) || empty($payload['schema']) || !is_array($payload['schema'])) {
            return $payload;
        }

        $schema = $payload['schema'];
        $devices = (isset($schema['devices']) && is_array($schema['devices'])) ? $schema['devices'] : array();
        $token = $this->resolveDeviceBindingToken($userId, false, $devices);
        $localDevices = $this->getDevicesWithLiveStatus($userId, false, $token);
        if ($localDevices !== array()) {
            $devices = $localDevices;
            $schema['devices'] = $localDevices;
        } elseif ($devices === array()) {
            $devicesPayload = $this->fetchRemoteIotDevices($userId);
            if (!empty($devicesPayload['devices']) && is_array($devicesPayload['devices'])) {
                $devices = $devicesPayload['devices'];
                $schema['devices'] = $devices;
            }
        }

        $total = count($devices);
        $online = 0;
        foreach ($devices as $device) {
            if (!empty($device['online'])) {
                $online++;
            }
        }
        $offline = max(0, $total - $online);

        if (!isset($schema['page']) || !is_array($schema['page'])) {
            $schema['page'] = array();
        }
        if (!isset($schema['page']['summary']) || !is_array($schema['page']['summary'])) {
            $schema['page']['summary'] = array();
        }
        $schema['page']['summary']['total'] = $total;
        $schema['page']['summary']['online'] = $online;
        $schema['page']['summary']['offline'] = $offline;
        if (!isset($schema['page']['header']) || !is_array($schema['page']['header'])) {
            $schema['page']['header'] = array(
                'eyebrow' => 'Smart Home',
                'title' => 'My Devices',
            );
        }
        $schema['page']['header']['subtitle'] = $total . ' products · ' . $online . ' online';
        $schema['deviceCount'] = $total;
        $schema['metrics'] = array(
            'total' => $total,
            'online' => $online,
            'offline' => $offline,
        );

        $payload['schema'] = $schema;
        $payload['deviceCount'] = $total;
        $payload['access_token_hint'] = 'dynamic';

        return $payload;
    }

    /**
     * Fetch live IoT devices from the public IoT API for the logged-in user.
     */
    public function fetchRemoteIotDevices(int $userId): array
    {
        $devices = $this->getDevicesForUser($userId, false);
        $token = $this->resolveDeviceBindingToken($userId, false, $devices);
        $local = $this->getDevicesWithLiveStatus($userId, false, $token);
        $baseUrl = rtrim($this->getPublicApiBaseUrl(), '/');
        $total = count($local);
        $online = 0;
        $nodeIds = array();
        foreach ($local as $device) {
            if (!empty($device['online'])) {
                $online++;
            }
            if (!is_array($device)) {
                continue;
            }
            $nid = trim((string) ($device['node_id'] ?? ''));
            if ($nid === '') {
                continue;
            }
            $nodeIds[] = $nid;
            $plain = preg_replace('/^socket_/i', '', $nid);
            if ($plain !== '' && strcasecmp($plain, $nid) !== 0) {
                $nodeIds[] = $plain;
            }
        }

        return array(
            'success' => true,
            'user_id' => $userId,
            'total'   => $total,
            'online'  => $online,
            'offline' => max(0, $total - $online),
            'node_ids'=> array_values(array_unique($nodeIds)),
            'devices' => $local,
            'source'  => 'local',
            'iotApiUrl' => $baseUrl,
        );
    }

    /**
     * GET JSON from remote IoT API (CURLRequest with stream fallback).
     */
    private function httpGetJson(string $url, string $token): ?array
    {
        try {
            if (class_exists('\Config\Services')) {
                $client = \Config\Services::curlrequest();
                $response = $client->get($url, array(
                    'headers' => array(
                        'Accept'        => 'application/json',
                        // Token goes in Authorization header only — consistent with httpPostJson.
                        'Authorization' => 'Bearer ' . $token,
                    ),
                    'timeout' => 45,
                    'http_errors' => false,
                ));
                $body = json_decode((string) $response->getBody(), true);
                if (is_array($body)) {
                    return $body;
                }
            }
        } catch (\Throwable $e) {
            log_message('error', 'IoT curl fetch failed: ' . $e->getMessage());
        }

        $context = stream_context_create(array(
            'http' => array(
                'method' => 'GET',
                'timeout' => 45,
                'header' => "Accept: application/json\r\nAuthorization: Bearer " . $token . "\r\n",
            ),
            'ssl' => array(
                'verify_peer' => true,
                'verify_peer_name' => true,
            ),
        ));

        $raw = @file_get_contents($url, false, $context);
        if ($raw === false || $raw === '') {
            return null;
        }

        $body = json_decode($raw, true);
        return is_array($body) ? $body : null;
    }

    private function isPlaceholderToken(string $token): bool
    {
        $value = strtolower(trim($token));
        $blocked = array(
            'dummy-token', 'dummy', 'test', 'default', 'token', 'sample',
            'your-access-token', 'access_token', 'null', 'undefined',
        );

        return $value === '' || in_array($value, $blocked, true);
    }

    private function dbColumnExists(string $table, string $column): bool
    {
        try {
            return in_array($column, $this->db->getFieldNames($table), true);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function getGeneratedSchema(int $userId): array
    {
        $row = $this->db->table('iot_dashboard_schemas')
            ->where('user_id', $userId)
            ->get()
            ->getRowArray();

        if (!$row || empty($row['schema_json'])) {
            return array();
        }

        $schema = json_decode((string) $row['schema_json'], true);
        if (!is_array($schema)) {
            return array();
        }

        unset($schema['all_nodes']);

        return $schema;
    }

    /**
     * Latest IoT UI shell from any account. Live devices are applied by the caller.
     */
    private function getSharedIotSchemaTemplate(): array
    {
        try {
            $row = $this->db->table('iot_dashboard_schemas')
                ->select('schema_json')
                ->where('schema_json !=', '')
                ->orderBy('updated_at', 'DESC')
                ->get()
                ->getRowArray();
        } catch (\Throwable $e) {
            return array();
        }

        if (!$row || empty($row['schema_json'])) {
            return array();
        }

        $schema = json_decode((string) $row['schema_json'], true);
        if (!is_array($schema)) {
            return array();
        }

        unset($schema['all_nodes']);

        return $schema;
    }

    public function getSchemaWithLiveMetrics(int $userId, bool $isAdmin = false): array
    {
        $schema = $this->getGeneratedSchema($userId);
        $devices = $this->getDevicesForUser($userId, $isAdmin);
        $accessToken = $this->getSavedAccessToken($userId, $isAdmin, $devices);
        $devices = $this->getDevicesWithLiveStatus($userId, $isAdmin, $accessToken);
        $sourceFp = $this->devicesSourceFingerprint($devices, $accessToken);
        $storedFp = $this->readSchemaSourceFingerprint($schema);
        $fingerprintStale = ($sourceFp !== '' && ($storedFp === '' || $storedFp !== $sourceFp));

        if ($schema === array() || $fingerprintStale || empty($schema['dataSources'])) {
            try {
                $generated = $this->generateAndPersistSchema($userId, $isAdmin, $accessToken);
                $schema = is_array($generated['schema'] ?? null) ? $generated['schema'] : $schema;
            } catch (\Throwable $e) {
                log_message('error', 'IoT auto schema sync failed: ' . $e->getMessage());
                if ($schema === array()) {
                    return array();
                }
            }
        }

        if ($schema === array()) {
            return array();
        }

        $allNodes = array();
        $mysqli = $this->getMysqliConnection();
        if ($mysqli instanceof \mysqli) {
            try {
                $nodesPayload = (new \App\Libraries\IotNodesStatusBuilder())->build($mysqli, $accessToken, $userId);
                $allNodes = is_array($nodesPayload['all_nodes'] ?? null) ? $nodesPayload['all_nodes'] : array();
            } catch (\Throwable $e) {
                log_message('error', 'IoT getAllNodesStatus failed: ' . $e->getMessage());
            }
        }

        $builder = new \App\Libraries\IotSduiSchemaBuilder();
        $template = $builder->build(
            $devices,
            $userId,
            $accessToken,
            $this->getPublicApiBaseUrl(),
            site_url('iot-dashboard/api')
        );
        $schema = $builder->ensureCompleteSchema($schema, $template);
        $schema = $builder->applyLiveMetrics($schema, $devices, $this->getPublicApiBaseUrl(), $allNodes, false);

        return $builder->stripHeavyPayload($schema, true, false);
    }

    /**
     * @param array<int, array<string, mixed>> $devices
     */
    private function devicesSourceFingerprint(array $devices, string $accessToken = ''): string
    {
        unset($accessToken);
        try {
            return (new \App\Libraries\IotSduiSchemaBuilder())->sourceFingerprint($devices);
        } catch (\Throwable $e) {
            log_message('error', 'IoT source fingerprint failed: ' . $e->getMessage());
            return '';
        }
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function readSchemaSourceFingerprint(array $schema): string
    {
        if (!empty($schema['sourceFingerprint']) && is_string($schema['sourceFingerprint'])) {
            return trim($schema['sourceFingerprint']);
        }
        if (!empty($schema['meta']['sourceFingerprint']) && is_string($schema['meta']['sourceFingerprint'])) {
            return trim((string) $schema['meta']['sourceFingerprint']);
        }

        return '';
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<int, array<string, mixed>> $devices
     * @return array<string, mixed>
     */
    private function stampSchemaSourceFingerprint(array $schema, array $devices, string $accessToken = ''): array
    {
        $fingerprint = $this->devicesSourceFingerprint($devices, $accessToken);
        if ($fingerprint === '') {
            return $schema;
        }
        $schema['sourceFingerprint'] = $fingerprint;
        if (!isset($schema['meta']) || !is_array($schema['meta'])) {
            $schema['meta'] = array();
        }
        $schema['meta']['sourceFingerprint'] = $fingerprint;
        $schema['meta']['mappingSyncedAt'] = date('c');

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    public function getAllNodesStatus(int $userId, string $accessToken = '', bool $isAdmin = false): array
    {
        $mysqli = $this->getMysqliConnection();
        if (!$mysqli instanceof \mysqli) {
            return array(
                'success' => false,
                'message' => 'Database connection unavailable.',
                'url'     => 'action=getAllNodesStatus',
                'token'   => $accessToken,
                'all_nodes' => array(),
            );
        }

        if ($accessToken === '') {
            $devices = $this->getDevicesForUser($userId, $isAdmin);
            $accessToken = $this->getSavedAccessToken($userId, $isAdmin, $devices);
        }

        $payload = (new \App\Libraries\IotNodesStatusBuilder())->build($mysqli, $accessToken, $userId);
        $payload['success'] = true;

        return $payload;
    }

    private function getMysqliConnection(): ?\mysqli
    {
        if (isset($this->db->connID) && $this->db->connID instanceof \mysqli) {
            return $this->db->connID;
        }

        return null;
    }

    public function countDeviceStats(array $devices): array
    {
        return (new \App\Libraries\IotSduiSchemaBuilder())->countDeviceStats($devices);
    }

    /**
     * Retrieve a schema by the raw access token (SHA-256 matched).
     * Used by the public token-based endpoint.
     */
    public function getGeneratedSchemaByToken(string $accessToken): array
    {
        $hash = hash('sha256', $accessToken);

        $row = $this->db->table('iot_dashboard_schemas')
            ->where('access_token_hash', $hash)
            ->get()
            ->getRowArray();

        if (!$row || empty($row['schema_json'])) {
            return array();
        }

        $schema = json_decode((string) $row['schema_json'], true);
        return is_array($schema) ? $schema : array();
    }

    public function getSchemaMetaByUserId(int $userId): array
    {
        $row = $this->db->table('iot_dashboard_schemas')
            ->select('schema_version, created_at, updated_at')
            ->where('user_id', $userId)
            ->get()
            ->getRowArray();

        return $row ?: array();
    }

    // -------------------------------------------------------------------------
    // Internal helpers
    // -------------------------------------------------------------------------

    private function getDevicesByWhere(string $where, array $params): array
    {
        $sql = "
            SELECT
                p.id,
                p.user_id,
                p.phone,
                p.email,
                p.node_id,
                p.device_type,
                p.vendor_type,
                p.vendor_name,
                p.name,
                p.internet,
                p.power,
                p.model_name,
                p.model_number,
                p.module_type,
                p.add_gateway,
                p.is_added,
                p.prod_category,
                p.category_id,
                p.vendor_id,
                p.access_token,
                p.dual_mode,
                p.dual_id,
                p.brand_logo AS device_brand_logo,
                (
                    SELECT pc.name
                    FROM productcats pc
                    WHERE pc.user_id = p.user_id
                      AND (CAST(pc.id AS CHAR) = CAST(p.category_id AS CHAR)
                           OR LOWER(TRIM(pc.name)) = LOWER(TRIM(p.name))
                           OR LOWER(TRIM(pc.name)) = LOWER(TRIM(p.device_type))
                           OR LOWER(TRIM(pc.name)) = LOWER(TRIM(p.prod_category)))
                    ORDER BY
                        CASE WHEN CAST(pc.id AS CHAR) = CAST(p.category_id AS CHAR) THEN 1
                             WHEN LOWER(TRIM(pc.name)) = LOWER(TRIM(p.name))        THEN 2
                             WHEN LOWER(TRIM(pc.name)) = LOWER(TRIM(p.device_type)) THEN 3
                             ELSE 4 END,
                        pc.id DESC
                    LIMIT 1
                ) AS product_category_name,
                COALESCE(
                    (
                        SELECT CASE
                            WHEN TRIM(vp.model_logo) LIKE 'http%' OR TRIM(vp.model_logo) LIKE '/%' OR TRIM(vp.model_logo) LIKE 'files/%'
                                THEN NULLIF(TRIM(vp.model_logo), '')
                            ELSE CONCAT('files/model_logo/', TRIM(vp.model_logo))
                        END
                        FROM vendorproducts vp
                        WHERE NULLIF(TRIM(vp.model_logo), '') IS NOT NULL
                          AND (
                                LOWER(TRIM(vp.modelname)) = LOWER(TRIM(p.model_name))
                             OR LOWER(TRIM(vp.modelno)) = LOWER(TRIM(p.model_number))
                             OR LOWER(TRIM(vp.modelname)) = LOWER(TRIM(p.model_number))
                             OR LOWER(TRIM(vp.modelno)) = LOWER(TRIM(p.model_name))
                             OR LOWER(REPLACE(TRIM(vp.modelname), ' ', '')) = LOWER(REPLACE(TRIM(p.model_name), ' ', ''))
                             OR LOWER(REPLACE(TRIM(vp.modelno), ' ', '')) = LOWER(REPLACE(TRIM(p.model_number), ' ', ''))
                             OR LOWER(REPLACE(TRIM(vp.modelname), ' ', '')) = LOWER(REPLACE(TRIM(p.model_number), ' ', ''))
                             OR LOWER(REPLACE(TRIM(vp.modelno), ' ', '')) = LOWER(REPLACE(TRIM(p.model_name), ' ', ''))
                             OR LOWER(TRIM(vp.description)) = LOWER(TRIM(p.name))
                             OR LOWER(TRIM(vp.description)) = LOWER(TRIM(p.device_type))
                             OR LOWER(TRIM(vp.modelname)) = LOWER(TRIM(p.name))
                             OR LOWER(TRIM(vp.modelname)) = LOWER(TRIM(p.device_type))
                          )
                        ORDER BY
                            CASE
                                WHEN LOWER(TRIM(vp.modelname)) = LOWER(TRIM(p.model_name)) THEN 1
                                WHEN LOWER(TRIM(vp.modelno)) = LOWER(TRIM(p.model_number)) THEN 2
                                WHEN LOWER(TRIM(vp.description)) = LOWER(TRIM(p.name)) THEN 3
                                WHEN LOWER(TRIM(vp.description)) = LOWER(TRIM(p.device_type)) THEN 4
                                ELSE 5
                            END,
                            CASE WHEN CAST(vp.user_id AS CHAR) = CAST(p.user_id AS CHAR) THEN 0 ELSE 1 END,
                            vp.id DESC
                        LIMIT 1
                    ),
                    (
                        SELECT COALESCE(NULLIF(pc.img_path,''), NULLIF(pc.product_image,''))
                        FROM productcats pc
                        WHERE pc.user_id = p.user_id
                          AND (CAST(pc.id AS CHAR) = CAST(p.category_id AS CHAR)
                               OR LOWER(TRIM(pc.name)) = LOWER(TRIM(p.name))
                               OR LOWER(TRIM(pc.name)) = LOWER(TRIM(p.device_type))
                               OR LOWER(TRIM(pc.name)) = LOWER(TRIM(p.prod_category)))
                        ORDER BY
                            CASE WHEN CAST(pc.id AS CHAR) = CAST(p.category_id AS CHAR) THEN 1
                                 WHEN LOWER(TRIM(pc.name)) = LOWER(TRIM(p.name))        THEN 2
                                 WHEN LOWER(TRIM(pc.name)) = LOWER(TRIM(p.device_type)) THEN 3
                                 ELSE 4 END,
                            pc.id DESC
                        LIMIT 1
                    )
                ) AS product_image,
                (
                    SELECT b.name
                    FROM brands b
                    WHERE b.user_id = p.user_id
                      AND (CAST(b.id AS CHAR) = CAST(p.vendor_id AS CHAR)
                           OR CAST(b.id AS CHAR) = CAST(p.vendor_type AS CHAR)
                           OR CAST(b.id AS CHAR) = CAST(p.vendor_name AS CHAR)
                           OR LOWER(TRIM(b.name)) = LOWER(TRIM(p.vendor_name))
                           OR LOWER(TRIM(b.name)) = LOWER(TRIM(p.vendor_type)))
                    ORDER BY
                        CASE WHEN CAST(b.id AS CHAR) = CAST(p.vendor_id AS CHAR)   THEN 1
                             WHEN LOWER(TRIM(b.name)) = LOWER(TRIM(p.vendor_name)) THEN 2
                             WHEN CAST(b.id AS CHAR) = CAST(p.vendor_type AS CHAR) THEN 3
                             ELSE 4 END,
                        b.id DESC
                    LIMIT 1
                ) AS brand_name,
                COALESCE(NULLIF(p.brand_logo,''), (
                    SELECT COALESCE(NULLIF(b.img_path,''), NULLIF(b.brandlogo,''))
                    FROM brands b
                    WHERE b.user_id = p.user_id
                      AND (CAST(b.id AS CHAR) = CAST(p.vendor_id AS CHAR)
                           OR CAST(b.id AS CHAR) = CAST(p.vendor_type AS CHAR)
                           OR CAST(b.id AS CHAR) = CAST(p.vendor_name AS CHAR)
                           OR LOWER(TRIM(b.name)) = LOWER(TRIM(p.vendor_name))
                           OR LOWER(TRIM(b.name)) = LOWER(TRIM(p.vendor_type)))
                    ORDER BY
                        CASE WHEN CAST(b.id AS CHAR) = CAST(p.vendor_id AS CHAR)   THEN 1
                             WHEN LOWER(TRIM(b.name)) = LOWER(TRIM(p.vendor_name)) THEN 2
                             WHEN CAST(b.id AS CHAR) = CAST(p.vendor_type AS CHAR) THEN 3
                             ELSE 4 END,
                        b.id DESC
                    LIMIT 1
                ), (
                    SELECT COALESCE(NULLIF(b.img_path,''), NULLIF(b.brandlogo,''))
                    FROM brands b
                    WHERE COALESCE(NULLIF(b.img_path,''), NULLIF(b.brandlogo,'')) IS NOT NULL
                      AND (LOWER(TRIM(b.name)) = LOWER(TRIM(p.vendor_name))
                           OR LOWER(TRIM(b.name)) = LOWER(TRIM(p.vendor_type))
                           OR CAST(b.id AS CHAR) = CAST(p.vendor_id AS CHAR))
                    ORDER BY
                        CASE WHEN LOWER(TRIM(b.name)) = LOWER(TRIM(p.vendor_name)) THEN 1
                             WHEN CAST(b.id AS CHAR) = CAST(p.vendor_id AS CHAR) THEN 2
                             ELSE 3 END,
                        b.id DESC
                    LIMIT 1
                )) AS brand_logo
            FROM efactorproduct p
            $where
            ORDER BY p.id DESC
        ";

        try {
            $rows = $this->uniqueRows($this->db->query($sql, $params)->getResultArray());
        } catch (\Throwable $e) {
            log_message('error', 'IotDashboardModel getDevicesByWhere failed: ' . $e->getMessage());
            return array();
        }
        $devices = array();
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $device = $this->normalizeDevice($row);
            $device['profile_row'] = true;
            $device['owner_user_id'] = trim((string) ($row['user_id'] ?? ''));
            $device['owner_phone'] = trim((string) ($row['phone'] ?? ''));
            $device['owner_email'] = trim((string) ($row['email'] ?? ''));
            $devices[] = $device;
        }

        return $this->sortDevicesOnlineFirst($devices);
    }

    /**
     * Online devices first, then offline — stable within each group.
     */
    public function sortDevicesOnlineFirst(array $devices): array
    {
        usort($devices, function (array $a, array $b): int {
            $aOnline = !empty($a['online']) ? 1 : 0;
            $bOnline = !empty($b['online']) ? 1 : 0;
            if ($aOnline !== $bOnline) {
                return $bOnline <=> $aOnline;
            }

            $aName = strtolower((string) ($a['product_name'] ?? $a['productName'] ?? $a['name'] ?? ''));
            $bName = strtolower((string) ($b['product_name'] ?? $b['productName'] ?? $b['name'] ?? ''));
            return $aName <=> $bName;
        });

        return $devices;
    }

    private function normalizeDevice(array $row): array
    {
        return \App\Libraries\IotDeviceNormalizer::fromRow($row, $this->getPublicApiBaseUrl());
    }

    private function uniqueRows(array $rows): array
    {
        $seen   = array();
        $unique = array();
        foreach ($rows as $row) {
            // Always key by product row id so every efactorproduct record appears in preview.
            $key = (string) ($row['id'] ?? ('row-' . count($unique)));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $unique[]   = $row;
        }
        return $unique;
    }

    private function cleanText($value): string
    {
        $value = html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8');
        $value = strip_tags($value);
        $value = str_replace(array(chr(34) . '>', chr(39) . '>', '>'), ' ', $value);
        $value = preg_replace('/\s+/', ' ', $value);
        return trim((string) $value);
    }

    private function assetUrl(?string $path): string
    {
        $path = trim((string) $path);
        if ($path === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }
        if (strpos($path, '/') !== false) {
            return base_url(ltrim($path, '/'));
        }
        return base_url('files/brand_logo/' . rawurlencode($path));
    }

    private function isOnline($value): bool
    {
        $value = strtolower(trim((string) $value));
        return in_array($value, array('1', 'true', 'yes', 'online', 'connected'), true);
    }

    private function isPowerOn($value): bool
    {
        $value = strtolower(trim((string) $value));
        return in_array($value, array('1', '01', 'true', 'yes', 'on'), true);
    }

    // -------------------------------------------------------------------------
    // DB schema bootstrap — runs on every instantiation (cheap IF NOT EXISTS)
    // -------------------------------------------------------------------------

    private function ensureSchema(): void
    {
        // Main schema table — keyed by user_id, also indexed by token hash
        $this->db->query("
            CREATE TABLE IF NOT EXISTS `iot_dashboard_schemas` (
                `id`                BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
                `user_id`           INT UNSIGNED     NOT NULL,
                `access_token`      VARCHAR(1024)    NOT NULL DEFAULT '',
                `access_token_hash` CHAR(64)         NOT NULL DEFAULT '',
                `schema_json`       LONGTEXT         NOT NULL,
                `schema_version`    VARCHAR(32)      NOT NULL DEFAULT '2.2.0',
                `created_at`        DATETIME         NULL,
                `updated_at`        DATETIME         NULL,
                PRIMARY KEY (`id`),
                UNIQUE  KEY `uq_user_id`    (`user_id`),
                INDEX   `idx_token_hash`    (`access_token_hash`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        // Add access_token_hash column to existing installations that don't have it yet
        $this->ensureColumn(
            'iot_dashboard_schemas',
            'access_token_hash',
            "ALTER TABLE `iot_dashboard_schemas`
             ADD COLUMN `access_token_hash` CHAR(64) NOT NULL DEFAULT '' AFTER `user_id`,
             ADD INDEX  `idx_token_hash` (`access_token_hash`)"
        );

        $this->ensureColumn(
            'iot_dashboard_schemas',
            'access_token',
            "ALTER TABLE `iot_dashboard_schemas`
             ADD COLUMN `access_token` VARCHAR(1024) NOT NULL DEFAULT '' AFTER `user_id`"
        );

        $this->ensureAccessTokenColumnWidth('iot_dashboard_schemas', 'access_token', 1024);

        // Standalone v8 table (kept for backward compat with iot_api_creation.php)
        $this->db->query("
            CREATE TABLE IF NOT EXISTS `iot_dashboard_token_schemas` (
                `id`                BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
                `access_token_hash` CHAR(64)         NOT NULL,
                `schema_json`       LONGTEXT         NOT NULL,
                `schema_version`    VARCHAR(32)      NOT NULL DEFAULT '2.0.0',
                `created_at`        DATETIME         NULL,
                `updated_at`        DATETIME         NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `access_token_hash` (`access_token_hash`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS `productcats` (
                `id` int NOT NULL AUTO_INCREMENT,
                `user_id` int NOT NULL DEFAULT 0,
                `name` varchar(255) DEFAULT NULL,
                `product_image` varchar(500) DEFAULT NULL,
                `img_path` varchar(500) DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8
        ");
        $this->db->query("
            CREATE TABLE IF NOT EXISTS `brands` (
                `id` int NOT NULL AUTO_INCREMENT,
                `user_id` int NOT NULL DEFAULT 0,
                `name` varchar(255) DEFAULT NULL,
                `brandlogo` varchar(500) DEFAULT NULL,
                `img_path` varchar(500) DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8
        ");

        // Extra columns on related tables
        $this->ensureColumn('productcats',    'img_path',    "ALTER TABLE `productcats`    ADD COLUMN `img_path`    VARCHAR(500) NULL AFTER `product_image`");
        $this->ensureColumn('brands',         'img_path',    "ALTER TABLE `brands`         ADD COLUMN `img_path`    VARCHAR(500) NULL AFTER `brandlogo`");
        $this->ensureColumn('efactorproduct', 'vendor_name', "ALTER TABLE `efactorproduct` ADD COLUMN `vendor_name` VARCHAR(255) NULL");
        $this->ensureColumn('efactorproduct', 'vendor_type', "ALTER TABLE `efactorproduct` ADD COLUMN `vendor_type` VARCHAR(255) NULL AFTER `vendor_name`");
        $this->ensureColumn('efactorproduct', 'access_token',"ALTER TABLE `efactorproduct` ADD COLUMN `access_token` VARCHAR(255) NULL AFTER `vendor_type`");
        $this->ensureColumn('efactorproduct', 'node_id', "ALTER TABLE `efactorproduct` ADD COLUMN `node_id` VARCHAR(255) NULL");
        $this->ensureColumn('efactorproduct', 'device_type', "ALTER TABLE `efactorproduct` ADD COLUMN `device_type` VARCHAR(255) NULL");
        $this->ensureColumn('efactorproduct', 'name', "ALTER TABLE `efactorproduct` ADD COLUMN `name` VARCHAR(255) NULL");
        $this->ensureColumn('efactorproduct', 'power', "ALTER TABLE `efactorproduct` ADD COLUMN `power` VARCHAR(50) NULL");
        $this->ensureColumn('efactorproduct', 'model_name', "ALTER TABLE `efactorproduct` ADD COLUMN `model_name` VARCHAR(255) NULL");
        $this->ensureColumn('efactorproduct', 'model_number', "ALTER TABLE `efactorproduct` ADD COLUMN `model_number` VARCHAR(255) NULL");
        $this->ensureColumn('efactorproduct', 'add_gateway', "ALTER TABLE `efactorproduct` ADD COLUMN `add_gateway` VARCHAR(50) NULL");
        $this->ensureColumn('efactorproduct', 'is_added', "ALTER TABLE `efactorproduct` ADD COLUMN `is_added` VARCHAR(50) NULL");
        $this->ensureColumn('efactorproduct', 'prod_category', "ALTER TABLE `efactorproduct` ADD COLUMN `prod_category` VARCHAR(255) NULL");
        $this->ensureColumn('efactorproduct', 'vendor_id', "ALTER TABLE `efactorproduct` ADD COLUMN `vendor_id` VARCHAR(255) NULL");
        $this->ensureColumn('efactorproduct', 'brand_logo', "ALTER TABLE `efactorproduct` ADD COLUMN `brand_logo` VARCHAR(500) NULL");
        $this->ensureColumn('efactorproduct', 'phone', "ALTER TABLE `efactorproduct` ADD COLUMN `phone` VARCHAR(50) NULL");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS `vendorproducts` (
                `id` int NOT NULL AUTO_INCREMENT,
                `user_id` int NOT NULL DEFAULT 0,
                `brand` varchar(255) DEFAULT NULL,
                `category` varchar(255) DEFAULT NULL,
                `product_type` varchar(255) DEFAULT NULL,
                `modelname` varchar(255) DEFAULT NULL,
                `modelno` varchar(255) DEFAULT NULL,
                `description` text,
                `model_version` varchar(100) DEFAULT NULL,
                `Batch` varchar(100) DEFAULT NULL,
                `created_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8
        ");
    }

    private function ensureColumn(string $table, string $column, string $alterSql): void
    {
        try {
            $fields = $this->db->getFieldNames($table);
            if (!in_array($column, $fields, true)) {
                $this->db->query($alterSql);
            }
        } catch (\Throwable $e) {
            log_message('error', 'IotDashboardModel ensureColumn failed: ' . $e->getMessage());
        }
    }

    private function ensureAccessTokenColumnWidth(string $table, string $column, int $minLength): void
    {
        try {
            $row = $this->db->query("
                SELECT CHARACTER_MAXIMUM_LENGTH AS max_len
                FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = ?
                  AND COLUMN_NAME = ?
                LIMIT 1
            ", array($table, $column))->getRowArray();

            $current = (int) ($row['max_len'] ?? 0);
            if ($current > 0 && $current < $minLength) {
                $this->db->query("ALTER TABLE `{$table}` MODIFY COLUMN `{$column}` VARCHAR({$minLength}) NOT NULL DEFAULT ''");
            }
        } catch (\Throwable $e) {
            log_message('error', 'IotDashboardModel ensureAccessTokenColumnWidth failed: ' . $e->getMessage());
        }
    }
}
