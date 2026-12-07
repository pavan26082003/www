<?php

namespace App\Controllers;

use App\Models\AppHomePageModel;
use App\Models\IotDashboardModel;
use CodeIgniter\HTTP\ResponseInterface;

class AppHomePageController extends Security_Controller
{
    protected AppHomePageModel $appHomePageModel;

    /** Resolved public web root used for the upload, e.g. /var/www/html */
    private ?string $faceImageFilesRoot = null;

    /** Public URL path under web root, e.g. uploads/app_home_page_images/655 */
    private ?string $faceImagePublicRel = null;

    public function __construct()
    {
        $uri = strtolower((string) ($_SERVER['REQUEST_URI'] ?? ''));
        $isApi = strpos($uri, 'app-home-page/api') !== false;
        parent::__construct(! $isApi);
        $this->appHomePageModel = new AppHomePageModel();
    }

    /**
     * In-app Rating page (stars + comment). Opened from Account so Flutter
     * does not need a home textInput component.
     */
    public function rating()
    {
        helper(array('url'));
        $userId = (int) ($this->login_user->id ?? 0);
        if ($userId <= 0) {
            return redirect()->to(site_url('signin?redirect=app-home-page/rating'));
        }

        $logoUrlLight = 'https://efactor.tech/assets/images/efactor-logo.png';
        $logoUrlDark = 'https://efactor.tech/assets/images/efactor-logo_light.png';
        $appearanceMode = 'system';
        $accentColor = '#7c3aed';
        try {
            $cfg = $this->appHomePageModel->buildSchemaConfig($userId);
            if (!empty($cfg['logoUrl'])) {
                $logoUrlLight = (string) $cfg['logoUrl'];
            }
            if (!empty($cfg['logoUrlDark'])) {
                $logoUrlDark = (string) $cfg['logoUrlDark'];
            }
        } catch (\Throwable $e) {
            // keep default logos
        }
        try {
            if (class_exists(\App\Libraries\AppAppearance::class)) {
                $appearanceMode = \App\Libraries\AppAppearance::resolve($userId);
            }
        } catch (\Throwable $e) {
            $appearanceMode = 'system';
        }
        try {
            // The incoming patch called GridSduiSchemaBuilder::resolveThemeAccent(),
            // which is not in this codebase. Use it when present; otherwise the
            // saved Home theme accent.
            if (class_exists(\App\Libraries\GridSduiSchemaBuilder::class)
                && method_exists(\App\Libraries\GridSduiSchemaBuilder::class, 'resolveThemeAccent')) {
                $accentColor = (string) \App\Libraries\GridSduiSchemaBuilder::resolveThemeAccent($userId);
            } else {
                $layout = $this->appHomePageModel->getLayout($userId);
                $savedAccent = trim((string) ($layout['theme']['accentColor'] ?? ''));
                if (preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $savedAccent)) {
                    $accentColor = $savedAccent;
                }
            }
        } catch (\Throwable $e) {
            $accentColor = '#7c3aed';
        }

        return view('app_home_page/rating', array(
            'apiBase' => site_url('app-home-page/api'),
            'logoUrl' => $logoUrlLight,
            'logoUrlLight' => $logoUrlLight,
            'logoUrlDark' => $logoUrlDark,
            'appearanceMode' => $appearanceMode,
            'accentColor' => $accentColor,
        ));
    }

    /**
     * In-app profile photo page. Opened from the Account photo.
     * intent=change opens the camera, upload opens the gallery, remove confirms.
     */
    public function profilePhoto()
    {
        helper(array('url'));
        $userId = (int) ($this->login_user->id ?? 0);
        if ($userId <= 0) {
            return redirect()->to(site_url('signin?redirect=app-home-page/profile-photo'));
        }

        $intent = strtolower(trim((string) $this->request->getGet('intent')));
        if (!in_array($intent, array('change', 'upload', 'remove'), true)) {
            $intent = 'change';
        }

        $avatarUrl = '';
        $appearanceMode = 'system';
        $accentColor = '#7c3aed';
        try {
            $profile = $this->appHomePageModel->getUserProfile($userId);
            $avatarUrl = trim((string) ($profile['avatarUrl'] ?? ''));
        } catch (\Throwable $e) {
            $avatarUrl = '';
        }
        try {
            if (class_exists(\App\Libraries\AppAppearance::class)) {
                $appearanceMode = \App\Libraries\AppAppearance::resolve($userId);
            }
        } catch (\Throwable $e) {
            $appearanceMode = 'system';
        }
        try {
            $layout = $this->appHomePageModel->getLayout($userId);
            $savedAccent = trim((string) ($layout['theme']['accentColor'] ?? ''));
            if (preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $savedAccent)) {
                $accentColor = $savedAccent;
            }
        } catch (\Throwable $e) {
            $accentColor = '#7c3aed';
        }

        return view('app_home_page/profile_photo', array(
            'apiBase' => site_url('app-home-page/api'),
            'intent' => $intent,
            'avatarUrl' => $avatarUrl,
            'appearanceMode' => $appearanceMode,
            'accentColor' => $accentColor,
        ));
    }

    public function index()
    {
        helper(array('url'));

        $userId = (int) $this->login_user->id;
        $userEmail = $this->resolveUserEmail();
        $this->appHomePageModel->ensureUserDefaults($userId, $userEmail);
        $defaultLayout = $this->appHomePageModel->getDefaultLayout($userEmail, $userId);
        $savedLayout = $this->appHomePageModel->getLayout($userId);
        $layout = $this->appHomePageModel->mergeWithDefaults($defaultLayout, $savedLayout);
        $layout = $this->applyDbUserToProfile($layout, $userId);
        $loginUserProfile = $this->appHomePageModel->getUserProfile($userId);
        $schema = $this->appHomePageModel->getSchema($userId);
        $settingsMeta = $this->appHomePageModel->getSettingsMeta($userId);
        $iotDashboardModel = new IotDashboardModel();
        $iotDevices = array();
        $iotAccessToken = '';
        // New users get a default IoT schema on first App Home open (no manual Skema Generate).
        try {
            $iotDashboardModel->ensureSchemaForUser($userId, false);
        } catch (\Throwable $e) {
            log_message('error', 'App Home IoT schema ensure failed for user ' . $userId . ': ' . $e->getMessage());
        }
        try {
            $iotDevices = $iotDashboardModel->getDevicesForUser($userId);
        } catch (\Throwable $e) {
            log_message('error', 'App Home IoT devices failed for user ' . $userId . ': ' . $e->getMessage());
        }
        try {
            $iotAccessToken = $iotDashboardModel->resolveOnboardingAccessToken($userId, false, $iotDevices);
        } catch (\Throwable $e) {
            log_message('error', 'App Home IoT token failed for user ' . $userId . ': ' . $e->getMessage());
        }

        return view('app_home_page/index', array(
            'layout' => $layout,
            'defaultLayout' => $defaultLayout,
            'schema' => $schema,
            'settingsMeta' => $settingsMeta,
            'loginUserProfile' => $loginUserProfile,
            'userEmail' => $userEmail,
            'userId' => $userId,
            'apiBase' => site_url('app-home-page/api'),
            'iotApiUrl' => $iotDashboardModel->getPublicApiBaseUrl(),
            'iotAccessToken' => $iotAccessToken,
            'schemaApiUrl' => $this->appHomePageModel->getSchemaApiUrl($userId),
            'gridApiUrl' => $this->appHomePageModel->getGridApiUrl($userId),
            'pageUrl' => site_url('app-home-page'),
            'dashboardUrl' => site_url(''),
            'csrfName' => csrf_token(),
            'csrfHash' => csrf_hash(),
        ));
    }

    public function api(string $action = ''): ResponseInterface
    {
        if ((int) ($this->login_user->id ?? 0) <= 0) {
            return $this->jsonResponse(array('success' => false, 'message' => 'Unauthorized'), 401);
        }

        switch ($action) {
            case 'layout':
                if ($this->request->getMethod() === 'get') {
                    return $this->jsonResponse($this->getLayoutPayload());
                }
                if (in_array($this->request->getMethod(), array('post', 'put', 'patch'), true)) {
                    return $this->jsonResponse($this->saveLayoutPayload());
                }
                return $this->jsonResponse(array('success' => false, 'message' => 'Method not allowed'), 405);

            case 'profile':
                if ($this->request->getMethod() !== 'get') {
                    return $this->jsonResponse(array('success' => false, 'message' => 'Method not allowed'), 405);
                }
                $userId = (int) $this->login_user->id;
                $profile = $this->appHomePageModel->getUserProfile($userId);
                return $this->jsonResponse(array(
                    'success' => true,
                    'profile' => $profile,
                ));

            case 'profile-preferences':
                if ($this->request->getMethod() !== 'post') {
                    return $this->jsonResponse(array('success' => false, 'message' => 'Method not allowed'), 405);
                }
                return $this->jsonResponse($this->saveProfilePreferencesPayload());

            case 'profile-photo':
                if (strtolower($this->request->getMethod()) !== 'post') {
                    return $this->jsonResponse(array('success' => false, 'message' => 'Method not allowed'), 405);
                }
                $photoResult = $this->saveProfilePhotoPayload();
                $photoStatus = !empty($photoResult['success']) ? 200 : 400;
                if (($photoResult['message'] ?? '') === 'Not signed in') {
                    $photoStatus = 401;
                }
                return $this->jsonResponse($photoResult, $photoStatus);

            case 'rating-feedback':
                if (strtolower($this->request->getMethod()) !== 'post') {
                    return $this->jsonResponse(array('success' => false, 'message' => 'Method not allowed'), 405);
                }
                return $this->jsonResponse($this->saveHelpFeedbackPayload());

            case 'reset':
                if ($this->request->getMethod() !== 'post') {
                    return $this->jsonResponse(array('success' => false, 'message' => 'Method not allowed'), 405);
                }
                $userId = (int) $this->login_user->id;
                $userEmail = $this->resolveUserEmail();
                $defaultLayout = $this->appHomePageModel->getDefaultLayout($userEmail, $userId);
                $defaultLayout = $this->applyDbUserToProfile($defaultLayout, $userId);
                $defaultLayout = $this->appHomePageModel->sanitizeLayoutForSchema($defaultLayout);
                $schema = \App\Libraries\AppHomeSchemaBuilder::build(
                    $defaultLayout,
                    $this->appHomePageModel->buildSchemaConfig($userId, $userEmail)
                );
                $this->appHomePageModel->saveSettings($userId, $defaultLayout, $schema ?: array());
                return $this->jsonResponse(array(
                    'success' => true,
                    'layout' => $defaultLayout,
                    'schema' => $schema ?: array(),
                    'schemaApiUrl' => $this->appHomePageModel->getSchemaApiUrl($userId),
                ));

            case 'schema':
                if ($this->request->getMethod() === 'get') {
                    $userId = (int) $this->login_user->id;
                    $schema = $this->appHomePageModel->getSchema($userId);
                    return $this->jsonResponse(array(
                        'success' => true,
                        'schema' => $schema,
                        'schemaApiUrl' => $this->appHomePageModel->getSchemaApiUrl($userId),
                        'gridApiUrl' => $this->appHomePageModel->getGridApiUrl($userId),
                        'meta' => $this->appHomePageModel->getSettingsMeta($userId),
                    ));
                }
                return $this->jsonResponse(array('success' => false, 'message' => 'Method not allowed'), 405);

            case 'grid':
                if ($this->request->getMethod() !== 'get') {
                    return $this->jsonResponse(array('success' => false, 'message' => 'Method not allowed'), 405);
                }
                $userId = (int) $this->login_user->id;
                $layout = $this->appHomePageModel->mergeWithDefaults(
                    $this->appHomePageModel->getDefaultLayout(
                        (string) (session()->get('email') ?? ''),
                        $userId
                    ),
                    $this->appHomePageModel->getLayout($userId)
                );
                $content = is_array($layout['gridPage'] ?? null) ? $layout['gridPage'] : array();
                $gridApiUrl = $this->appHomePageModel->getGridApiUrl($userId);
                $ssoToken = $userId > 0 ? \App\Libraries\GridWebSso::issue($userId) : '';
                $schema = \App\Libraries\GridSduiSchemaBuilder::build(array(
                    'userId' => $userId,
                    'content' => $content,
                    'endpoint' => $gridApiUrl,
                    'ssoToken' => $ssoToken,
                ));
                return $this->jsonResponse(array(
                    'success' => true,
                    'pageId' => 'grid',
                    'routeId' => 'grid',
                    'gridApiUrl' => $gridApiUrl,
                    'content' => $schema['content'] ?? $content,
                    'schema' => $schema,
                ));

            case 'iot-access-token':
                if ($this->request->getMethod() !== 'get') {
                    return $this->jsonResponse(array('success' => false, 'message' => 'Method not allowed'), 405);
                }
                $iotModel = new IotDashboardModel();
                $userId = (int) $this->login_user->id;
                $devices = $iotModel->getDevicesForUser($userId);
                return $this->jsonResponse(array(
                    'success' => true,
                    'access_token' => $iotModel->resolveOnboardingAccessToken($userId, false, $devices),
                    'iotApiUrl' => $iotModel->getPublicApiBaseUrl(),
                ));

            case 'iot-devices':
                if ($this->request->getMethod() !== 'get') {
                    return $this->jsonResponse(array('success' => false, 'message' => 'Method not allowed'), 405);
                }
                try {
                    $iotModel = new IotDashboardModel();
                    $userId = (int) ($this->login_user->id ?? 0);
                    if ($userId <= 0) {
                        return $this->jsonResponse(array(
                            'success' => false,
                            'message' => 'Not signed in',
                        ), 401);
                    }
                    return $this->jsonResponse($iotModel->fetchRemoteIotDevices($userId));
                } catch (\Throwable $e) {
                    log_message('error', 'iot-devices endpoint failed: ' . $e->getMessage());
                    return $this->jsonResponse(array(
                        'success' => false,
                        'message' => 'IoT devices request failed: ' . $e->getMessage(),
                        'devices' => array(),
                    ), 200);
                }

            case 'iot-schema':
                if ($this->request->getMethod() !== 'get') {
                    return $this->jsonResponse(array('success' => false, 'message' => 'Method not allowed'), 405);
                }
                try {
                    $iotModel = new IotDashboardModel();
                    $userId = (int) ($this->login_user->id ?? 0);
                    if ($userId <= 0) {
                        return $this->jsonResponse(array(
                            'success' => false,
                            'message' => 'Not signed in',
                        ), 401);
                    }
                    $payload = $iotModel->fetchRemoteIotSchemaForStudio($userId);
                    // fetchRemoteIotSchema already calls ensureSchemaForUser; keep a hard fallback.
                    if (empty($payload['success']) || empty($payload['schema'])) {
                        try {
                            $ensured = $iotModel->ensureSchemaForUser($userId);
                            if (!empty($ensured['schema'])) {
                                log_message('info', 'IoT schema auto-generated via iot-schema API for user ' . $userId);
                                $payload = $iotModel->fetchRemoteIotSchemaForStudio($userId);
                            }
                        } catch (\Throwable $genErr) {
                            log_message('error', 'IoT schema auto-gen in iot-schema API failed: ' . $genErr->getMessage());
                        }
                    }
                    return $this->jsonResponse($payload);
                } catch (\Throwable $e) {
                    log_message('error', 'iot-schema endpoint failed: ' . $e->getMessage());
                    return $this->jsonResponse(array(
                        'success' => false,
                        'message' => 'IoT schema request failed: ' . $e->getMessage(),
                    ), 200);
                }

            case 'check-device':
                if (strtolower($this->request->getMethod()) !== 'post') {
                    return $this->jsonResponse(array('success' => false, 'message' => 'Method not allowed'), 405);
                }
                $iotModel = new IotDashboardModel();
                $userId = (int) ($this->login_user->id ?? 0);
                if ($userId <= 0) {
                    return $this->jsonResponse(array('success' => false, 'message' => 'Not signed in'), 401);
                }
                $payload = $this->request->getJSON(true);
                if (!is_array($payload)) {
                    $payload = $this->request->getPost();
                }
                if (!is_array($payload)) {
                    $payload = array();
                }
                $nodeId = $iotModel->extractNodeIdFromPayload($payload);
                if ($nodeId === '') {
                    return $this->jsonResponse(array('success' => false, 'message' => 'node_id is required.'), 400);
                }
                $devices = $iotModel->getDevicesForUser($userId);
                $accessToken = $iotModel->resolveOnboardingAccessToken($userId, false, $devices);
                $payload['node_id'] = $nodeId;
                $payload['access_token'] = $accessToken;
                $result = $iotModel->proxyV8DeviceApi('check_device', $payload, $accessToken, $nodeId);
                if (!isset($result['success'])) {
                    $result['success'] = !isset($result['status']) || strtolower((string) $result['status']) !== 'failure';
                }
                $result['node_id'] = $nodeId;
                return $this->jsonResponse($result, !empty($result['success']) ? 200 : 422);

            case 'add-wifi-node':
                if (strtolower($this->request->getMethod()) !== 'post') {
                    return $this->jsonResponse(array('success' => false, 'message' => 'Method not allowed'), 405);
                }
                $iotModel = new IotDashboardModel();
                $userId = (int) ($this->login_user->id ?? 0);
                if ($userId <= 0) {
                    return $this->jsonResponse(array('success' => false, 'message' => 'Not signed in'), 401);
                }
                $payload = $this->request->getJSON(true);
                if (!is_array($payload)) {
                    $payload = $this->request->getPost();
                }
                if (!is_array($payload)) {
                    $payload = array();
                }
                $nodeId = $iotModel->extractNodeIdFromPayload($payload);
                if ($nodeId === '') {
                    return $this->jsonResponse(array('success' => false, 'message' => 'node_id is required.'), 400);
                }
                $devices = $iotModel->getDevicesForUser($userId);
                $accessToken = $iotModel->resolveOnboardingAccessToken($userId, false, $devices);
                $payload['node_id'] = $nodeId;
                $payload['access_token'] = $accessToken;
                $result = $iotModel->proxyV8DeviceApi('add_wifi_node', $payload, $accessToken, $nodeId);
                if (!isset($result['success'])) {
                    $result['success'] = !isset($result['status']) || strtolower((string) $result['status']) !== 'failure';
                }
                $result['node_id'] = $nodeId;
                // After a successful add, return the refreshed device list so the app
                // can update "My Devices" immediately without a separate round-trip.
                if (!empty($result['success'])) {
                    try {
                        $refreshed = $iotModel->fetchRemoteIotDevices($userId);
                        $result['devices'] = $refreshed['devices'] ?? array();
                        $result['total']   = $refreshed['total']   ?? 0;
                        $result['online']  = $refreshed['online']  ?? 0;
                        $result['offline'] = $refreshed['offline'] ?? 0;
                    } catch (\Throwable $e) {
                        log_message('error', 'add-wifi-node post-refresh failed: ' . $e->getMessage());
                    }
                }
                return $this->jsonResponse($result, !empty($result['success']) ? 200 : 422);

            case 'device-power-toggle':
                if (strtolower($this->request->getMethod()) !== 'post') {
                    return $this->jsonResponse(array('success' => false, 'message' => 'Method not allowed'), 405);
                }
                $iotModel = new IotDashboardModel();
                $userId = (int) ($this->login_user->id ?? 0);
                if ($userId <= 0) {
                    return $this->jsonResponse(array('success' => false, 'message' => 'Not signed in'), 401);
                }
                $payload = $this->request->getJSON(true);
                if (!is_array($payload)) {
                    $payload = $this->request->getPost();
                }
                if (!is_array($payload)) {
                    $payload = array();
                }
                $result = $iotModel->toggleDevicePower($userId, $payload);
                // 202 Accepted = command validated/queued; keep success=true so optimistic UI stays on.
                return $this->jsonResponse($result, !empty($result['success']) ? 202 : 422);

            case 'remove-node':
                if (strtolower($this->request->getMethod()) !== 'post') {
                    return $this->jsonResponse(array('success' => false, 'message' => 'Method not allowed'), 405);
                }
                $iotModel = new IotDashboardModel();
                $userId = (int) ($this->login_user->id ?? 0);
                if ($userId <= 0) {
                    return $this->jsonResponse(array('success' => false, 'message' => 'Not signed in'), 401);
                }
                $payload = $this->request->getJSON(true);
                if (!is_array($payload)) {
                    $payload = $this->request->getPost();
                }
                if (!is_array($payload)) {
                    $payload = array();
                }
                $nodeId = $iotModel->extractNodeIdFromPayload($payload);
                if ($nodeId === '') {
                    return $this->jsonResponse(array('success' => false, 'message' => 'node_id is required.'), 400);
                }
                $devices = $iotModel->getDevicesForUser($userId);
                $accessToken = $iotModel->resolveOnboardingAccessToken($userId, false, $devices);
                $result = $iotModel->removeDeviceNode($nodeId, $accessToken);
                if (!isset($result['success'])) {
                    $result['success'] = !isset($result['status']) || strtolower((string) $result['status']) !== 'failure';
                }
                $result['node_id'] = $nodeId;
                // After a successful remove, return the refreshed device list so the app
                // can update "My Devices" immediately without a separate round-trip.
                if (!empty($result['success'])) {
                    try {
                        $refreshed = $iotModel->fetchRemoteIotDevices($userId);
                        $result['devices'] = $refreshed['devices'] ?? array();
                        $result['total']   = $refreshed['total']   ?? 0;
                        $result['online']  = $refreshed['online']  ?? 0;
                        $result['offline'] = $refreshed['offline'] ?? 0;
                    } catch (\Throwable $e) {
                        log_message('error', 'remove-node post-refresh failed: ' . $e->getMessage());
                    }
                }
                return $this->jsonResponse($result, !empty($result['success']) ? 200 : 422);

            case 'upload-face-image':
                if ($this->request->getMethod() !== 'post') {
                    return $this->jsonResponse(array('success' => false, 'message' => 'Method not allowed'), 405);
                }
                try {
                    $result = $this->uploadFaceImagePayload();
                    $status = !empty($result['success']) ? 200 : 422;
                    return $this->jsonResponse($result, $status);
                } catch (\Throwable $e) {
                    log_message('error', 'upload-face-image failed: ' . $e->getMessage());
                    return $this->jsonResponse(array(
                        'success' => false,
                        'message' => 'Upload failed: ' . $e->getMessage(),
                    ), 200);
                }

            case 'live-news':
                if ($this->request->getMethod() !== 'get') {
                    return $this->jsonResponse(array('success' => false, 'message' => 'Method not allowed'), 405);
                }
                try {
                    return $this->jsonResponse($this->fetchLiveNewsPayload(), 200);
                } catch (\Throwable $e) {
                    log_message('error', 'live-news failed: ' . $e->getMessage());
                    return $this->jsonResponse(array(
                        'success' => true,
                        'items' => $this->fallbackLiveNewsItems(),
                        'source' => 'fallback',
                        'message' => 'Using fallback headlines',
                    ), 200);
                }

            default:
                return $this->jsonResponse(array('success' => false, 'message' => 'Unknown action'), 404);
        }
    }

    /**
     * Live Mixed News tile: recent world RSS → unique title + image per face.
     */
    private function fetchLiveNewsPayload(): array
    {
        // Pull a larger unique pool so every cube face (and later spins) get distinct stories.
        $limit = max(1, min(24, (int) ($this->request->getGet('limit') ?? 24)));
        $feeds = array(
            array('url' => 'https://feeds.bbci.co.uk/news/world/rss.xml', 'source' => 'bbc-world'),
            array('url' => 'https://feeds.bbci.co.uk/news/rss.xml', 'source' => 'bbc-top'),
            array('url' => 'https://www.theguardian.com/world/rss', 'source' => 'guardian-world'),
            array('url' => 'https://rss.nytimes.com/services/xml/rss/nyt/World.xml', 'source' => 'nyt-world'),
            array('url' => 'https://feeds.bbci.co.uk/news/technology/rss.xml', 'source' => 'bbc-tech'),
        );

        $merged = array();
        $seen = array();
        $usedSource = '';
        foreach ($feeds as $feed) {
            $xml = $this->httpGetText($feed['url'], 10);
            if (!is_string($xml) || $xml === '') {
                continue;
            }
            $parsed = $this->parseNewsRssItems($xml, max($limit * 2, 16), $feed['source']);
            foreach ($parsed as $row) {
                $key = strtolower(preg_replace('/\s+/', ' ', (string) ($row['title'] ?? '')));
                if ($key === '' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $merged[] = $row;
            }
            if ($usedSource === '' && $parsed) {
                $usedSource = (string) $feed['source'];
            }
            // Keep merging across feeds until the pool is full (don't stop at the first feed).
            if (count($merged) >= $limit) {
                break;
            }
        }

        // Prefer stories from today / yesterday; keep older only if needed to fill faces.
        $recent = array();
        $older = array();
        $cutoff = time() - (48 * 3600);
        foreach ($merged as $row) {
            $ts = isset($row['publishedAt']) ? (int) $row['publishedAt'] : 0;
            if ($ts <= 0 || $ts >= $cutoff) {
                $recent[] = $row;
            } else {
                $older[] = $row;
            }
        }
        $items = array_slice(array_merge($recent, $older), 0, $limit);
        // Strip internal sort fields before JSON.
        $items = array_map(function ($row) {
            unset($row['publishedAt']);
            return $row;
        }, $items);

        // Rotate the pool by half-hour so a bare refresh does not always open on the same lead.
        if (count($items) > 4) {
            $offset = (int) floor(time() / 1800) % count($items);
            if ($offset > 0) {
                $items = array_merge(array_slice($items, $offset), array_slice($items, 0, $offset));
            }
        }

        if (!$items) {
            return array(
                'success' => true,
                'items' => $this->fallbackLiveNewsItems($limit),
                'source' => 'fallback',
                'fetchedAt' => gmdate('c'),
            );
        }

        return array(
            'success' => true,
            'items' => array_values($items),
            'source' => $usedSource !== '' ? $usedSource : 'rss',
            'fetchedAt' => gmdate('c'),
        );
    }

    private function fallbackLiveNewsItems(int $limit = 4): array
    {
        $fallback = array(
            array(
                'title' => 'World headlines',
                'subtitle' => 'Live news briefing',
                'body' => 'Live world headlines will appear here when the news feed is available.',
                'image' => 'https://images.unsplash.com/photo-1504711434969-e33886168f5c?auto=format&fit=crop&w=900&q=80',
                'url' => '',
                'ageLabel' => 'News',
            ),
            array(
                'title' => 'Top stories today',
                'subtitle' => 'Live news briefing',
                'body' => 'Top stories from today will appear here when the news feed is available.',
                'image' => 'https://images.unsplash.com/photo-1495020689067-958852a98b85?auto=format&fit=crop&w=900&q=80',
                'url' => '',
                'ageLabel' => 'News',
            ),
            array(
                'title' => 'Global updates',
                'subtitle' => 'Live news briefing',
                'body' => 'Global updates will appear here when the news feed is available.',
                'image' => 'https://images.unsplash.com/photo-1585829365295-ab7cd400c167?auto=format&fit=crop&w=900&q=80',
                'url' => '',
                'ageLabel' => 'News',
            ),
            array(
                'title' => 'Latest briefing',
                'subtitle' => 'Live news briefing',
                'body' => 'The latest briefing will appear here when the news feed is available.',
                'image' => 'https://images.unsplash.com/photo-1503694978374-8a2fa6063c06?auto=format&fit=crop&w=900&q=80',
                'url' => '',
                'ageLabel' => 'News',
            ),
        );
        return array_slice($fallback, 0, max(1, $limit));
    }

    private function httpGetText(string $url, int $timeoutSec = 8): string
    {
        $timeoutSec = max(3, min(20, $timeoutSec));
        // Try strict SSL first, then retry without verify (AMPPS/Windows often lacks CA bundle).
        $attempts = array(true, false);
        foreach ($attempts as $verifyPeer) {
            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                curl_setopt_array($ch, array(
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_CONNECTTIMEOUT => $timeoutSec,
                    CURLOPT_TIMEOUT => $timeoutSec,
                    CURLOPT_USERAGENT => 'EFactorAppHome/1.0 (+live-news)',
                    CURLOPT_SSL_VERIFYPEER => $verifyPeer,
                    CURLOPT_SSL_VERIFYHOST => $verifyPeer ? 2 : 0,
                    CURLOPT_HTTPHEADER => array('Accept: application/rss+xml, application/xml, text/xml, */*'),
                ));
                $body = curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                if ($body !== false && $code >= 200 && $code < 300 && trim((string) $body) !== '') {
                    return (string) $body;
                }
                continue;
            }

            $ctx = stream_context_create(array(
                'http' => array(
                    'timeout' => $timeoutSec,
                    'header' => "User-Agent: EFactorAppHome/1.0 (+live-news)\r\nAccept: application/rss+xml, application/xml, text/xml, */*\r\n",
                ),
                'ssl' => array(
                    'verify_peer' => $verifyPeer,
                    'verify_peer_name' => $verifyPeer,
                ),
            ));
            $body = @file_get_contents($url, false, $ctx);
            if (is_string($body) && trim($body) !== '') {
                return $body;
            }
        }
        return '';
    }

    private function parseNewsRssItems(string $xml, int $limit = 4, string $sourceLabel = 'News'): array
    {
        $prev = libxml_use_internal_errors(true);
        $feed = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($feed === false) {
            return array();
        }
        $channel = $feed->channel ?? $feed;
        if (!isset($channel->item)) {
            return array();
        }
        $fallbackImages = array(
            'https://images.unsplash.com/photo-1504711434969-e33886168f5c?auto=format&fit=crop&w=900&q=80',
            'https://images.unsplash.com/photo-1495020689067-958852a98b85?auto=format&fit=crop&w=900&q=80',
            'https://images.unsplash.com/photo-1585829365295-ab7cd400c167?auto=format&fit=crop&w=900&q=80',
            'https://images.unsplash.com/photo-1503694978374-8a2fa6063c06?auto=format&fit=crop&w=900&q=80',
        );
        $items = array();
        $index = 0;
        foreach ($channel->item as $item) {
            $entFlags = ENT_QUOTES;
            if (defined('ENT_HTML5')) {
                $entFlags = ENT_QUOTES | ENT_HTML5;
            }
            $title = trim(html_entity_decode((string) ($item->title ?? ''), $entFlags, 'UTF-8'));
            if ($title === '') {
                continue;
            }
            $link = trim((string) ($item->link ?? ''));
            $fullDesc = trim(html_entity_decode(strip_tags((string) ($item->description ?? '')), $entFlags, 'UTF-8'));
            $fullDesc = preg_replace('/\s+/u', ' ', $fullDesc);
            $desc = $fullDesc;
            if (function_exists('mb_substr')) {
                $desc = mb_substr($fullDesc, 0, 140);
            } else {
                $desc = substr($fullDesc, 0, 140);
            }
            $image = $this->extractRssItemImage($item);
            if ($image === '') {
                $image = $fallbackImages[$index % count($fallbackImages)];
            } else {
                // Prefer a larger BBC thumbnail when the feed only ships 240px.
                $image = preg_replace('#(/ace/standard/)240(/)#i', '${1}800${2}', $image);
            }
            $pubRaw = trim((string) ($item->pubDate ?? ''));
            $publishedAt = $pubRaw !== '' ? (int) strtotime($pubRaw) : 0;
            $ageLabel = 'Live';
            if ($publishedAt > 0) {
                $ageHours = max(0, (int) floor((time() - $publishedAt) / 3600));
                if ($ageHours < 24) {
                    $ageLabel = 'Today';
                } elseif ($ageHours < 48) {
                    $ageLabel = 'Yesterday';
                } else {
                    $ageLabel = $sourceLabel !== '' ? $sourceLabel : 'News';
                }
            } elseif ($sourceLabel !== '') {
                $ageLabel = $sourceLabel;
            }
            $items[] = array(
                'title' => $title,
                'subtitle' => $desc !== '' ? $desc : $ageLabel,
                'body' => $fullDesc !== '' ? $fullDesc : ($desc !== '' ? $desc : $title),
                'image' => $image,
                'url' => $link,
                'publishedAt' => $publishedAt,
                'ageLabel' => $ageLabel,
            );
            $index += 1;
            if (count($items) >= $limit) {
                break;
            }
        }
        return $items;
    }

    private function extractRssItemImage(\SimpleXMLElement $item): string
    {
        $namespaces = $item->getNamespaces(true);
        if (isset($namespaces['media'])) {
            $media = $item->children($namespaces['media']);
            if (isset($media->thumbnail)) {
                foreach ($media->thumbnail as $thumb) {
                    $attrs = $thumb->attributes();
                    $url = trim((string) ($attrs['url'] ?? ''));
                    if ($url !== '' && preg_match('#^https?://#i', $url)) {
                        return $url;
                    }
                }
            }
            if (isset($media->content)) {
                foreach ($media->content as $content) {
                    $attrs = $content->attributes();
                    $url = trim((string) ($attrs['url'] ?? ''));
                    $medium = strtolower((string) ($attrs['medium'] ?? ''));
                    $type = strtolower((string) ($attrs['type'] ?? ''));
                    if ($url !== '' && preg_match('#^https?://#i', $url)
                        && ($medium === 'image' || strpos($type, 'image/') === 0 || preg_match('/\.(jpe?g|png|webp|gif)(\?|$)/i', $url))) {
                        return $url;
                    }
                }
            }
        }
        if (isset($item->enclosure)) {
            $attrs = $item->enclosure->attributes();
            $url = trim((string) ($attrs['url'] ?? ''));
            $type = strtolower((string) ($attrs['type'] ?? ''));
            if ($url !== '' && preg_match('#^https?://#i', $url)
                && (strpos($type, 'image/') === 0 || preg_match('/\.(jpe?g|png|webp|gif)(\?|$)/i', $url))) {
                return $url;
            }
        }
        $desc = (string) ($item->description ?? '');
        if ($desc !== '' && preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', $desc, $m)) {
            $url = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($url !== '' && preg_match('#^https?://#i', $url)) {
                return $url;
            }
        }
        return '';
    }

    private function getLayoutPayload(): array
    {
        $userId = (int) $this->login_user->id;
        $userEmail = $this->resolveUserEmail();
        $this->appHomePageModel->ensureUserDefaults($userId, $userEmail);
        $defaultLayout = $this->appHomePageModel->getDefaultLayout($userEmail, $userId);
        $saved = $this->appHomePageModel->getLayout($userId);
        $layout = $this->appHomePageModel->mergeWithDefaults($defaultLayout, $saved);
        $layout = $this->applyDbUserToProfile($layout, $userId);
        $schema = $this->appHomePageModel->getSchema($userId);

        return array(
            'success' => true,
            'layout' => $layout,
            'profile' => $this->appHomePageModel->getUserProfile($userId),
            'schema' => $schema,
            'schemaApiUrl' => $this->appHomePageModel->getSchemaApiUrl($userId),
            'meta' => $this->appHomePageModel->getSettingsMeta($userId),
        );
    }

    private function saveLayoutPayload(): array
    {
        $payload = $this->request->getJSON(true);
        if (!is_array($payload)) {
            $payload = $this->request->getPost();
        }

        if (!is_array($payload) || empty($payload['layout']) || !is_array($payload['layout'])) {
            return array('success' => false, 'message' => 'Invalid layout payload');
        }

        if (empty($payload['schema']) || !is_array($payload['schema'])) {
            return array('success' => false, 'message' => 'Schema is required. Generate schema from the mobile preview before saving.');
        }

        $userId = (int) $this->login_user->id;
        $layout = $this->sanitizeLayoutForSave($payload['layout']);
        $layout = $this->applyDbUserToProfile($layout, $userId);
        $layout = $this->appHomePageModel->sanitizeLayoutForSchema($layout);
        // Rebuild from V3 provisioner so get_schema matches Flutter's server-driven-mobile-app contract
        // (including static UI templates when selected).
        $schema = \App\Libraries\AppHomeSchemaBuilder::build(
            $layout,
            $this->appHomePageModel->buildSchemaConfig($userId, $this->resolveUserEmail())
        );
        if (empty($schema) || !is_array($schema)) {
            // Fall back to client schema only if Node provision fails.
            $schema = $payload['schema'];
        }
        try {
            $saved = $this->appHomePageModel->saveSettings($userId, $layout, $schema);
        } catch (\Throwable $e) {
            log_message('error', 'App home saveSettings exception: ' . $e->getMessage());
            return array(
                'success' => false,
                'message' => 'Failed to save layout and schema to database: ' . $e->getMessage(),
            );
        }

        if (!$saved) {
            return array(
                'success' => false,
                'message' => 'Failed to save layout and schema to database',
            );
        }

        $storedLayout = $this->appHomePageModel->getLayout($userId);
        if (!empty($storedLayout)) {
            $layout = $storedLayout;
        }

        return array(
            'success' => true,
            'message' => 'Layout and schema saved to database',
            'layout' => $layout,
            'profile' => $this->appHomePageModel->getUserProfile($userId),
            'schema' => $this->appHomePageModel->getSchema($userId),
            'schemaApiUrl' => $this->appHomePageModel->getSchemaApiUrl($userId),
            'meta' => $this->appHomePageModel->getSettingsMeta($userId),
            'csrfName' => csrf_token(),
            'csrfHash' => csrf_hash(),
        );
    }

    private function sanitizeLayoutForSave(array $layout): array
    {
        unset($layout['activeFacePage']);

        if (!isset($layout['activePage']) || $layout['activePage'] === '') {
            $layout['activePage'] = 'home';
        }
        if ($layout['activePage'] === 'settings') {
            $layout['activePage'] = 'profile';
        }

        // Home, IoT, Grid, Profile for every user. Drop a saved Alerts/Reports third tab.
        $layout = \App\Models\AppHomePageModel::applySharedBottomNav($layout);

        // Keep UI template selection for schema rebuild.
        if (isset($layout['theme']) && is_array($layout['theme']) && !empty($layout['theme']['staticUiTemplate']) && empty($layout['staticUiTemplate'])) {
            $layout['staticUiTemplate'] = $layout['theme']['staticUiTemplate'];
        }
        if (!empty($layout['staticUiTemplate']) && isset($layout['theme']) && is_array($layout['theme'])) {
            $layout['theme']['staticUiTemplate'] = $layout['staticUiTemplate'];
        }

        return $layout;
    }

    private function resolveUserEmail(): string
    {
        if ($this->login_user && !empty($this->login_user->email)) {
            return (string) $this->login_user->email;
        }

        if ($this->login_user && !empty($this->login_user->first_name)) {
            return (string) $this->login_user->first_name;
        }

        return '';
    }

    /**
     * Overlay live users-table fields onto layout profile (name, email, phone, member ID).
     * Language and notification prefs remain from saved layout.
     */
    private function applyDbUserToProfile(array $layout, int $userId): array
    {
        $profile = $this->appHomePageModel->getUserProfile($userId);

        if (!isset($layout['profilePage']) || !is_array($layout['profilePage'])) {
            $layout['profilePage'] = array();
        }

        $language = $layout['profilePage']['language'] ?? 'English (India)';
        $notificationsEnabled = array_key_exists('notificationsEnabled', $layout['profilePage'])
            ? (bool) $layout['profilePage']['notificationsEnabled']
            : true;
        $languageOptions = $layout['profilePage']['languageOptions'] ?? null;
        $privacyPolicyText = $layout['profilePage']['privacyPolicyText'] ?? ($layout['profilePage']['privacyPolicy'] ?? null);

        $layout['profilePage']['name'] = $profile['name'];
        $layout['profilePage']['email'] = $profile['email'];
        $layout['profilePage']['phone'] = $profile['phone'];
        $layout['profilePage']['memberId'] = $profile['memberId'];
        $layout['profilePage']['avatarUrl'] = $profile['avatarUrl'] ?? '';
        $layout['profilePage']['language'] = $language;
        $layout['profilePage']['notificationsEnabled'] = $notificationsEnabled;
        if (is_array($languageOptions) && $languageOptions !== array()) {
            $layout['profilePage']['languageOptions'] = $languageOptions;
        }
        if (is_string($privacyPolicyText) && trim($privacyPolicyText) !== '') {
            $layout['profilePage']['privacyPolicyText'] = trim($privacyPolicyText);
        }

        if ($profile['email'] !== '') {
            if (!isset($layout['welcome']) || !is_array($layout['welcome'])) {
                $layout['welcome'] = array();
            }
            $layout['welcome']['email'] = $profile['email'];
        }

        return $layout;
    }

    /**
     * Account → Help report. Stored in app_home_help_feedback, separate from layout settings.
     */
    private function saveHelpFeedbackPayload(): array
    {
        $userId = (int) ($this->login_user->id ?? 0);
        if ($userId <= 0) {
            return array('success' => false, 'message' => 'Not signed in');
        }

        $payload = $this->request->getJSON(true);
        if (!is_array($payload)) {
            $payload = $this->request->getPost();
        }
        if (!is_array($payload)) {
            $payload = array();
        }

        $profile = $this->appHomePageModel->getUserProfile($userId);

        return $this->appHomePageModel->saveHelpFeedback($userId, $payload, $profile);
    }

    /**
     * Change or upload writes the existing profile image. Remove clears it.
     *
     * @return array{success: bool, message: string, avatarUrl?: string}
     */
    private function saveProfilePhotoPayload(): array
    {
        $userId = (int) ($this->login_user->id ?? 0);
        if ($userId <= 0) {
            return array('success' => false, 'message' => 'Not signed in');
        }

        $intent = strtolower(trim((string) $this->request->getPost('intent')));
        if ($intent === 'remove') {
            return $this->appHomePageModel->removeAccountProfilePhoto($userId);
        }

        $file = $this->request->getFile('profile_image_file');
        if (!$file || !$file->isValid()) {
            $file = $this->request->getFile('avatar') ?: $this->request->getFile('image') ?: $this->request->getFile('file');
        }
        if (!$file || !$file->isValid()) {
            return array('success' => false, 'message' => 'No valid image file uploaded.');
        }

        return $this->appHomePageModel->saveAccountProfilePhoto($userId, (string) $file->getTempName());
    }

    /**
     * Persist Profile tab preferences (language / notifications) and rebuild schema.
     */
    private function saveProfilePreferencesPayload(): array
    {
        $userId = (int) ($this->login_user->id ?? 0);
        if ($userId <= 0) {
            return array('success' => false, 'message' => 'Not signed in');
        }

        $payload = $this->request->getJSON(true);
        if (!is_array($payload)) {
            $payload = $this->request->getPost();
        }
        if (!is_array($payload)) {
            $payload = array();
        }

        $userEmail = $this->resolveUserEmail();
        $layout = $this->appHomePageModel->mergeWithDefaults(
            $this->appHomePageModel->getDefaultLayout($userEmail, $userId),
            $this->appHomePageModel->getLayout($userId)
        );
        $layout = $this->applyDbUserToProfile($layout, $userId);
        if (!isset($layout['profilePage']) || !is_array($layout['profilePage'])) {
            $layout['profilePage'] = array();
        }

        $changed = false;
        if (array_key_exists('notificationsEnabled', $payload)) {
            $layout['profilePage']['notificationsEnabled'] = filter_var(
                $payload['notificationsEnabled'],
                FILTER_VALIDATE_BOOLEAN,
                FILTER_NULL_ON_FAILURE
            );
            if ($layout['profilePage']['notificationsEnabled'] === null) {
                $layout['profilePage']['notificationsEnabled'] = !empty($payload['notificationsEnabled']);
            }
            $changed = true;
        }
        if (isset($payload['language']) && is_string($payload['language'])) {
            $language = trim($payload['language']);
            if ($language !== '' && mb_strlen($language) <= 64) {
                $allowed = $layout['profilePage']['languageOptions'] ?? array(
                    'English (India)', 'English (US)', 'Hindi', 'Arabic', 'French', 'Spanish',
                );
                if (!is_array($allowed) || $allowed === array() || in_array($language, $allowed, true)) {
                    $layout['profilePage']['language'] = $language;
                    $changed = true;
                }
            }
        }
        if (isset($payload['privacyPolicyText']) && is_string($payload['privacyPolicyText'])) {
            $text = trim($payload['privacyPolicyText']);
            if ($text !== '' && mb_strlen($text) <= 8000) {
                $layout['profilePage']['privacyPolicyText'] = $text;
                $changed = true;
            }
        }
        $appearanceRaw = $payload['appearance'] ?? ($payload['themeMode'] ?? null);
        if ($appearanceRaw !== null && $appearanceRaw !== '') {
            $appearance = class_exists(\App\Libraries\AppAppearance::class)
                ? \App\Libraries\AppAppearance::normalize($appearanceRaw)
                : 'system';
            $layout['profilePage']['appearance'] = $appearance;
            if (class_exists(\App\Libraries\AppAppearance::class)) {
                \App\Libraries\AppAppearance::save($userId, $appearance);
            }
            $changed = true;
        }

        if (!$changed) {
            return array(
                'success' => false,
                'message' => 'No valid profile preferences supplied',
            );
        }

        $layout = $this->appHomePageModel->sanitizeLayoutForSchema($layout);
        $schema = \App\Libraries\AppHomeSchemaBuilder::build(
            $layout,
            $this->appHomePageModel->buildSchemaConfig($userId, $userEmail)
        );
        $this->appHomePageModel->saveSettings($userId, $layout, $schema ?: array());

        $appearance = (string) ($layout['profilePage']['appearance'] ?? 'system');
        // Do not return the full schema here. Replacing the tree resets the
        // Flutter route to Home even when the user is on Profile/IoT/Grid.
        return array(
            'success' => true,
            'message' => 'Profile preferences saved',
            'profilePage' => $layout['profilePage'],
            'appearance' => $appearance,
            'themeMode' => $appearance,
            'followSystem' => ($appearance === 'system'),
            'watchOsAppearance' => ($appearance === 'system'),
            'overrideSystemBrightness' => ($appearance !== 'system'),
            'reloadSchema' => false,
            'preserveNavigation' => true,
            'keepCurrentRoute' => true,
        );
    }

    private function uploadFaceImagePayload(): array
    {
        $userId = (int) ($this->login_user->id ?? 0);
        if ($userId <= 0) {
            return array('success' => false, 'message' => 'Not signed in');
        }

        if (empty($_FILES) && strtoupper($this->request->getMethod()) === 'POST') {
            $postMax = ini_get('post_max_size') ?: 'unknown';
            $uploadMax = ini_get('upload_max_filesize') ?: 'unknown';
            return array(
                'success' => false,
                'message' => 'Upload rejected by server limits (post_max_size=' . $postMax . ', upload_max_filesize=' . $uploadMax . ')',
            );
        }

        $file = $this->request->getFile('image');

        if (!$file || !$file->isValid()) {
            $err = 'missing file field "image"';
            if ($file) {
                try {
                    $err = $file->getErrorString() . ' (code ' . $file->getError() . ')';
                } catch (\Throwable $e) {
                    $err = 'invalid upload';
                }
            }
            return array('success' => false, 'message' => 'No valid image uploaded (' . $err . ')');
        }

        $allowed = array('image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/jpg', 'image/pjpeg');
        $mime = strtolower((string) $file->getMimeType());
        $clientMime = strtolower((string) $file->getClientMimeType());
        if (!in_array($mime, $allowed, true) && !in_array($clientMime, $allowed, true)) {
            $ext = strtolower((string) $file->getClientExtension());
            $allowedExt = array('jpg', 'jpeg', 'png', 'webp', 'gif');
            if (!in_array($ext, $allowedExt, true)) {
                return array('success' => false, 'message' => 'Please upload a JPG, PNG, WEBP, or GIF image');
            }
        }

        if ($file->getSize() > 5 * 1024 * 1024) {
            return array('success' => false, 'message' => 'Image is too large (max 5 MB)');
        }

        $uploadDir = $this->resolveFaceImageUploadDir($userId);
        if ($uploadDir === null) {
            return array(
                'success' => false,
                'message' => $this->faceImageUploadFolderError($userId),
            );
        }

        $ext = strtolower((string) $file->getExtension());
        if ($ext === '') {
            $ext = strtolower((string) $file->getClientExtension());
        }
        if ($ext === 'jpeg') {
            $ext = 'jpg';
        }
        if ($ext === '') {
            $extMap = array(
                'image/jpeg' => 'jpg',
                'image/jpg' => 'jpg',
                'image/pjpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                'image/gif' => 'gif',
            );
            $ext = $extMap[$mime] ?? $extMap[$clientMime] ?? 'jpg';
        }

        try {
            $suffix = bin2hex(random_bytes(4));
        } catch (\Throwable $e) {
            $suffix = substr(md5(uniqid('', true)), 0, 8);
        }
        $newName = 'face_' . time() . '_' . $suffix . '.' . preg_replace('/[^a-z0-9]+/', '', $ext);

        try {
            if (!$file->move($uploadDir, $newName, true)) {
                return array(
                    'success' => false,
                    'message' => 'Failed to save uploaded image. Check folder permissions for uploads/app_home_page_images/',
                );
            }
        } catch (\Throwable $e) {
            log_message('error', 'Face image move failed: ' . $e->getMessage());
            return array('success' => false, 'message' => 'Failed to save uploaded image: ' . $e->getMessage());
        }

        $publicRel = $this->faceImagePublicRel
            ?: ('uploads/app_home_page_images/' . $userId);
        $publicUrl = rtrim(base_url($publicRel), '/') . '/' . rawurlencode($newName);

        $cardId = trim((string) ($this->request->getPost('card_id') ?? ''));
        $faceIndexRaw = $this->request->getPost('face_index');
        $faceIndex = ($faceIndexRaw === null || $faceIndexRaw === '') ? null : max(0, min(3, (int) $faceIndexRaw));

        $savedToDb = false;
        try {
            $savedToDb = $this->appHomePageModel->recordFaceImage(
                $userId,
                $newName,
                rtrim($uploadDir, '/\\') . DIRECTORY_SEPARATOR . $newName,
                $publicUrl,
                $cardId !== '' ? $cardId : null,
                $faceIndex,
                $mime !== '' ? $mime : $clientMime,
                (int) $file->getSize()
            );
        } catch (\Throwable $e) {
            log_message('error', 'Face image DB log failed: ' . $e->getMessage());
        }

        return array(
            'success' => true,
            'message' => $savedToDb ? 'Image uploaded' : 'Image saved (database log skipped)',
            'url' => $publicUrl,
            'fileName' => $newName,
            'csrfName' => csrf_token(),
            'csrfHash' => csrf_hash(),
        );
    }

    /**
     * Preferred public folders under www (first writable wins).
     * Prefer uploads/ — files/ is often owned by root and not writable by PHP.
     *
     * @return list<string>
     */
    private function faceImageRelativeBases(): array
    {
        return array(
            'uploads/app_home_page_images',
            'assets/uploads/app_home_page_images',
            'files/app_home_page_images',
        );
    }

    /**
     * Resolve a writable upload directory under a public www folder.
     */
    private function resolveFaceImageUploadDir(int $userId): ?string
    {
        $this->faceImageFilesRoot = null;
        $this->faceImagePublicRel = null;
        $errors = array();

        foreach ($this->resolvePublicFilesRootCandidates() as $root) {
            foreach ($this->faceImageRelativeBases() as $relBase) {
                $relBase = trim(str_replace('\\', '/', $relBase), '/');
                $parent = $this->normalizePath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relBase));
                $dir = $this->normalizePath($parent . DIRECTORY_SEPARATOR . $userId);

                if (!$this->ensureWritableDirectory($dir, $errors)) {
                    continue;
                }
                if (!is_writable($dir)) {
                    @chmod($dir, 0777);
                }
                if (!is_writable($dir)) {
                    $errors[] = $dir;
                    continue;
                }

                $this->faceImageFilesRoot = $root;
                $this->faceImagePublicRel = $relBase . '/' . $userId;
                $this->ensurePublicFilesAccess($parent);
                $this->ensureUploadGuardFiles($dir);

                return $dir . DIRECTORY_SEPARATOR;
            }
        }

        if (!empty($errors)) {
            log_message('error', 'Face image upload folder not writable. Tried: ' . implode('; ', array_unique($errors)));
        }

        return null;
    }

    /**
     * Candidate web roots where a public files/uploads folder may live.
     *
     * @return list<string>
     */
    private function resolvePublicFilesRootCandidates(): array
    {
        $roots = array();
        $envRoot = trim((string) (getenv('APP_HOME_FILES_ROOT') ?: ''));
        if ($envRoot !== '') {
            $roots[] = $envRoot;
        }

        $baseCandidates = array();
        if (defined('FCPATH')) {
            $baseCandidates[] = rtrim(FCPATH, '/\\');
        }
        if (defined('ROOTPATH')) {
            $baseCandidates[] = dirname(rtrim(ROOTPATH, '/\\'));
            $baseCandidates[] = rtrim(ROOTPATH, '/\\');
        }
        $docRoot = rtrim(str_replace('\\', '/', (string) ($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
        if ($docRoot !== '') {
            $baseCandidates[] = $docRoot;
        }
        $cwd = getcwd();
        if (is_string($cwd) && $cwd !== '') {
            $baseCandidates[] = rtrim($cwd, '/\\');
        }

        $baseCandidates = array_values(array_unique(array_filter($baseCandidates)));

        // Prefer roots that already have a writable uploads/ or files/ tree.
        foreach ($baseCandidates as $root) {
            foreach (array('uploads', 'files/brand_logo', 'files/brandLogo', 'files') as $probe) {
                $path = $this->normalizePath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $probe));
                if (is_dir($path) && is_writable($path)) {
                    $roots[] = $root;
                    break;
                }
            }
        }

        foreach ($baseCandidates as $root) {
            $roots[] = $root;
        }

        return array_values(array_unique(array_filter($roots)));
    }

    /**
     * Create each segment of a directory path and attempt to make it writable.
     */
    private function ensureWritableDirectory(string $targetDir, array &$errors = array()): bool
    {
        $targetDir = $this->normalizePath($targetDir);
        if ($targetDir === '') {
            return false;
        }

        $normalized = str_replace('\\', '/', $targetDir);
        $isWindowsDrive = (bool) preg_match('/^[A-Za-z]:/', $normalized);
        $parts = explode('/', trim($normalized, '/'));
        $current = $isWindowsDrive ? (array_shift($parts) . '/') : '/';

        // Linux absolute paths must keep leading slash; Windows keeps "C:/".
        if (!$isWindowsDrive && isset($normalized[0]) && $normalized[0] === '/') {
            $current = '/';
        }

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            $current .= $part . '/';
            $segment = rtrim(str_replace('/', DIRECTORY_SEPARATOR, $current), DIRECTORY_SEPARATOR);
            if (is_dir($segment)) {
                if (!is_writable($segment)) {
                    @chmod($segment, 0775);
                    if (!is_writable($segment)) {
                        @chmod($segment, 0777);
                    }
                }
                continue;
            }
            if (!@mkdir($segment, 0775) && !is_dir($segment)) {
                @mkdir($segment, 0777, true);
            }
            if (!is_dir($segment)) {
                $errors[] = $segment;
                return false;
            }
            @chmod($segment, 0775);
            if (!is_writable($segment)) {
                @chmod($segment, 0777);
            }
        }

        return is_dir($targetDir) && is_writable($targetDir);
    }

    private function normalizePath(string $path): string
    {
        $path = str_replace(array('/', '\\'), DIRECTORY_SEPARATOR, trim($path));
        return rtrim($path, DIRECTORY_SEPARATOR);
    }

    private function ensureUploadGuardFiles(string $dir): void
    {
        $index = $dir . DIRECTORY_SEPARATOR . 'index.html';
        if (!is_file($index)) {
            @file_put_contents($index, '');
        }
    }

    private function faceImageUploadFolderError(int $userId): string
    {
        $hintPaths = array();
        foreach ($this->resolvePublicFilesRootCandidates() as $root) {
            foreach ($this->faceImageRelativeBases() as $relBase) {
                $hintPaths[] = $this->normalizePath(
                    $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relBase) . DIRECTORY_SEPARATOR . $userId
                ) . DIRECTORY_SEPARATOR;
            }
        }
        $hintPaths = array_values(array_unique(array_filter($hintPaths)));
        $primary = $hintPaths[0] ?? ('uploads/app_home_page_images/' . $userId . '/');
        $primaryParent = dirname(rtrim($primary, '/\\'));

        return 'Unable to create upload folder. On the server run (SSH): '
            . 'sudo mkdir -p ' . $primaryParent . ' '
            . '&& sudo chown -R www-data:www-data ' . $primaryParent . ' '
            . '&& sudo chmod -R 775 ' . $primaryParent
            . ' — preferred path is uploads/app_home_page_images/ (under www). '
            . 'Or create ' . $primary . ' with owner/group matching PHP (www-data) and mode 775.';
    }

    private function ensurePublicFilesAccess(string $filesRoot): void
    {
        if (!is_dir($filesRoot)) {
            @mkdir($filesRoot, 0775, true);
        }
        if (is_dir($filesRoot) && !is_writable($filesRoot)) {
            @chmod($filesRoot, 0775);
            if (!is_writable($filesRoot)) {
                @chmod($filesRoot, 0777);
            }
        }
        $htaccess = $filesRoot . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all granted\n</IfModule>\n");
        }
        $index = $filesRoot . DIRECTORY_SEPARATOR . 'index.html';
        if (!is_file($index)) {
            @file_put_contents($index, '');
        }
    }

    private function jsonResponse(array $data, int $status = 200): ResponseInterface
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            $json = json_encode(array(
                'success' => false,
                'message' => 'JSON encode failed: ' . json_last_error_msg(),
            ));
            $status = 500;
        }

        return $this->response
            ->setStatusCode($status)
            ->setContentType('application/json')
            ->setHeader('Cache-Control', 'private, no-cache, no-store, max-age=0, must-revalidate')
            ->setHeader('Pragma', 'no-cache')
            ->setBody($json);
    }
}
