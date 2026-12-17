<?php

namespace App\Libraries;

/**
 * Marks IoT devices as dual from:
 * 1) efactorproduct.dual_mode='enable' + dual_id (hardware pair by peer node_id)
 * 2) vendorproducts.model_type='dual' + vendorproduct_components (catalog dual)
 *
 * Hardware pairs collapse to one home card; dual_components hold both peers
 * for /iot-dashboard/dual → view_page_ui.
 */
class IotDualModelResolver
{
    /**
     * @param array<int, mixed> $devices
     * @return array<int, mixed>
     */
    public static function attach(\mysqli $db, array $devices): array
    {
        $prepared = array();
        foreach ($devices as $device) {
            $prepared[] = is_array($device) ? self::markNormal($device) : $device;
        }

        if ($prepared === array()) {
            return $prepared;
        }

        try {
            $prepared = self::attachHardwareDuals($db, $prepared);
            $prepared = self::attachVendorDuals($db, $prepared);
        } catch (\Throwable $e) {
            return $prepared;
        }

        $faced = array();
        foreach ($prepared as $device) {
            $faced[] = is_array($device) ? self::applySharedDualFace($device) : $device;
        }

        return $faced;
    }

    /**
     * @param array<string, mixed> $device
     * @return array<string, mixed>
     */
    private static function markNormal(array $device): array
    {
        $device['is_dual'] = false;
        $device['model_type'] = 'normal';
        $device['dual_model_id'] = 0;
        $device['dual_components'] = array();
        $device['dual_pair_source'] = '';
        $device['dual_peer_node_id'] = '';
        unset($device['dual_hidden']);

        return $device;
    }

    /**
     * Collapse bidirectional efactorproduct dual_mode/dual_id pairs into one home card.
     *
     * @param array<int, mixed> $devices
     * @return array<int, mixed>
     */
    private static function attachHardwareDuals(\mysqli $db, array $devices): array
    {
        $byNode = array();
        foreach ($devices as $index => $device) {
            if (!is_array($device)) {
                continue;
            }
            $nodeKey = self::nodeKey($device['node_id'] ?? '');
            if ($nodeKey !== '') {
                $byNode[$nodeKey] = $index;
            }
        }

        if ($byNode === array()) {
            return $devices;
        }

        $pairGroups = array();
        $assigned = array();

        foreach ($devices as $index => $device) {
            if (!is_array($device) || isset($assigned[$index])) {
                continue;
            }
            if (!self::isHardwareDualEnabled($device)) {
                continue;
            }

            $nodeId = trim((string) ($device['node_id'] ?? ''));
            $peerId = trim((string) ($device['dual_id'] ?? $device['dual_peer_node_id'] ?? ''));
            if ($nodeId === '' || $peerId === '') {
                continue;
            }

            $peerKey = self::nodeKey($peerId);
            $peerIndex = $byNode[$peerKey] ?? null;
            $peer = is_int($peerIndex) && isset($devices[$peerIndex]) && is_array($devices[$peerIndex])
                ? $devices[$peerIndex]
                : self::loadPeerDevice($db, $peerId);

            $members = array($device);
            if (is_array($peer)) {
                $members[] = $peer;
            }

            $canonical = self::canonicalPairKey($nodeId, $peerId);
            if ($canonical === '' || isset($pairGroups[$canonical])) {
                continue;
            }

            $pairGroups[$canonical] = array(
                'primary_index' => $index,
                'peer_index' => is_int($peerIndex) ? $peerIndex : null,
                'members' => $members,
            );
            $assigned[$index] = true;
            if (is_int($peerIndex)) {
                $assigned[$peerIndex] = true;
            }
        }

        if ($pairGroups === array()) {
            return $devices;
        }

        $vendorMap = self::loadVendorProductMap($db);
        $hide = array();

        foreach ($pairGroups as $group) {
            $primaryIndex = (int) $group['primary_index'];
            $peerIndex = $group['peer_index'];
            $members = $group['members'];
            $primary = $devices[$primaryIndex];
            if (!is_array($primary)) {
                continue;
            }

            // Prefer the lower product id as the home dual card when both peers are listed.
            if (is_int($peerIndex) && isset($devices[$peerIndex]) && is_array($devices[$peerIndex])) {
                $peerDevice = $devices[$peerIndex];
                $primaryId = (int) ($primary['product_id'] ?? $primary['id'] ?? 0);
                $peerProductId = (int) ($peerDevice['product_id'] ?? $peerDevice['id'] ?? 0);
                if ($peerProductId > 0 && ($primaryId <= 0 || $peerProductId < $primaryId)) {
                    $hide[$primaryIndex] = true;
                    $primaryIndex = $peerIndex;
                    $primary = $peerDevice;
                    $peerIndex = (int) $group['primary_index'];
                } else {
                    $hide[$peerIndex] = true;
                }
            }

            $nodeId = trim((string) ($primary['node_id'] ?? ''));
            $peerNodeId = '';
            foreach ($members as $member) {
                if (!is_array($member)) {
                    continue;
                }
                $memberNode = trim((string) ($member['node_id'] ?? ''));
                if ($memberNode !== '' && self::nodeKey($memberNode) !== self::nodeKey($nodeId)) {
                    $peerNodeId = $memberNode;
                    break;
                }
            }
            if ($peerNodeId === '') {
                $peerNodeId = trim((string) ($primary['dual_id'] ?? ''));
            }

            $components = self::buildHardwareComponents($members, $vendorMap);
            $online = false;
            $power = false;
            foreach ($members as $member) {
                if (!is_array($member)) {
                    continue;
                }
                if (!empty($member['online']) || IotDeviceNormalizer::isOnline($member['internet'] ?? ($member['status'] ?? null))) {
                    $online = true;
                }
                if (!empty($member['powerOn']) || !empty($member['power']) || IotDeviceNormalizer::isPowerOn($member['power'] ?? null)) {
                    $power = true;
                }
            }

            $primary['is_dual'] = true;
            $primary['model_type'] = 'dual';
            $primary['dual_pair_source'] = 'hardware';
            $primary['dual_peer_node_id'] = $peerNodeId;
            $primary['dual_id'] = $peerNodeId !== '' ? $peerNodeId : trim((string) ($primary['dual_id'] ?? ''));
            $primary['dual_mode'] = 'enable';
            $primary['dual_model_id'] = 0;
            $primary['dual_components'] = $components;
            $pairedTitle = self::hardwareCardTitle($components);
            if ($pairedTitle !== '') {
                $primary['product_name'] = $pairedTitle;
                $primary['name'] = $pairedTitle;
            }
            $primary = self::fillImageFromComponents($primary, $components);
            $primary['online'] = $online;
            $primary['status'] = $online ? 'Online' : 'Offline';
            $primary['power'] = $power;
            $primary['powerOn'] = $power;

            if (isset($primary['actions']['onCardClick']) && is_array($primary['actions']['onCardClick'])) {
                $primary['actions']['onCardClick']['navigate'] = array(
                    'type' => 'dualDevices',
                    'node_id' => $nodeId,
                    'dual_peer_node_id' => $peerNodeId,
                    'source' => 'hardware',
                );
            }

            $devices[$primaryIndex] = $primary;
        }

        if ($hide === array()) {
            return $devices;
        }

        $collapsed = array();
        foreach ($devices as $index => $device) {
            if (isset($hide[$index])) {
                continue;
            }
            $collapsed[] = $device;
        }

        return $collapsed;
    }

    /**
     * Existing vendorproducts dual-model matching (unchanged behaviour for catalog duals).
     *
     * @param array<int, mixed> $devices
     * @return array<int, mixed>
     */
    private static function attachVendorDuals(\mysqli $db, array $devices): array
    {
        if (!self::tableReady($db)) {
            return $devices;
        }

        $duals = self::loadDualProducts($db);
        if ($duals === array()) {
            return $devices;
        }

        $byKey = array();
        foreach ($duals as $dual) {
            foreach (array('modelno', 'modelname') as $field) {
                $key = self::key($dual[$field] ?? '');
                if ($key !== '' && !isset($byKey[$key])) {
                    $byKey[$key] = $dual;
                }
            }
        }

        $matched = array();
        $dualIds = array();
        foreach ($devices as $index => $device) {
            if (!is_array($device) || !empty($device['is_dual'])) {
                continue;
            }
            $dual = self::matchDevice($device, $byKey);
            if ($dual === null) {
                continue;
            }
            $matched[$index] = $dual;
            $dualIds[(int) $dual['id']] = true;
        }

        if ($matched === array()) {
            return $devices;
        }

        $components = self::loadComponents($db, array_keys($dualIds));
        foreach ($matched as $index => $dual) {
            $device = $devices[$index];
            $dualId = (int) $dual['id'];
            $nodeId = trim((string) ($device['node_id'] ?? ''));
            $device['is_dual'] = true;
            $device['model_type'] = 'dual';
            $device['dual_pair_source'] = 'vendor';
            $device['dual_model_id'] = $dualId;
            $device['dual_components'] = self::componentsForDevice(
                $components[$dualId] ?? array(),
                $nodeId
            );
            if (isset($device['actions']['onCardClick']) && is_array($device['actions']['onCardClick'])) {
                $device['actions']['onCardClick']['navigate'] = array(
                    'type' => 'dualDevices',
                    'node_id' => $nodeId,
                    'dual_model_id' => $dualId,
                    'source' => 'vendor',
                );
            }
            $devices[$index] = $device;
        }

        return $devices;
    }

    /**
     * @param array<string, mixed> $device
     */
    private static function isHardwareDualEnabled(array $device): bool
    {
        $mode = strtolower(trim((string) ($device['dual_mode'] ?? '')));
        if (!in_array($mode, array('enable', 'enabled', '1', 'true', 'yes', 'on'), true)) {
            return false;
        }
        $peer = trim((string) ($device['dual_id'] ?? $device['dual_peer_node_id'] ?? ''));

        return $peer !== '' && strtoupper($peer) !== 'NULL';
    }

    /**
     * One home card. Shared brand, name, and photo are shown once.
     * When brand, name, and photo all differ, the card keeps a dual badge and a dual icon.
     *
     * @param array<string, mixed> $device
     * @return array<string, mixed>
     */
    private static function applySharedDualFace(array $device): array
    {
        if (empty($device['is_dual'])) {
            $device['dual_face'] = '';
            return $device;
        }

        $components = $device['dual_components'] ?? array();
        if (!is_array($components) || count($components) < 2) {
            $device['dual_face'] = 'shared';
            return self::withDualPageCopy($device, is_array($components) ? $components : array());
        }

        $components = self::attachComponentBrandLogos($device, $components);
        $device['dual_components'] = $components;

        $brands = self::uniqueComponentTexts($components, array('brand', 'brand_name', 'vendor_name'));
        $names = self::uniqueComponentTexts($components, array('model_name', 'description', 'product_name', 'name'));
        $images = self::uniqueComponentTexts($components, array('model_logo', 'product_image', 'productImage'));
        $types = self::uniqueComponentTexts($components, array('category', 'device_type', 'devicetype'));
        $numbers = self::uniqueComponentTexts($components, array('model_number', 'model_no'));

        if (count($brands) === 1) {
            $device['brand_name'] = $brands[0];
            $device['brandName'] = $brands[0];
        } elseif (count($brands) > 1) {
            $device['brand_name'] = '';
            $device['brandName'] = '';
            $device['brandLogo'] = '';
            $device['brand_logo'] = '';
        }

        if (count($images) === 1) {
            $url = IotDeviceNormalizer::assetUrl($images[0]);
            if ($url === '') {
                $url = $images[0];
            }
            $device['product_image'] = $url;
            $device['productImage'] = $url;
        } elseif (count($images) > 1) {
            $device['product_image'] = '';
            $device['productImage'] = '';
        }

        if (count($numbers) === 1) {
            $device['model_number'] = $numbers[0];
            $device['modelNumber'] = $numbers[0];
            $device['model_no'] = $numbers[0];
        } elseif (count($numbers) > 1) {
            $device['model_number'] = '';
            $device['modelNumber'] = '';
            $device['model_no'] = '';
        }

        $mixed = count($names) > 1 && count($images) > 1 && count($brands) > 1;
        $device['dual_face'] = $mixed ? 'mixed' : 'shared';

        if ($mixed) {
            $device['product_name'] = '';
            $device['name'] = '';
            $device['device_type'] = 'dual';
            $device['devicetype'] = 'dual';
            return self::withDualPageCopy($device, $components);
        }

        if (count($names) === 1) {
            $device['product_name'] = $names[0];
            $device['name'] = $names[0];
        } elseif (count($names) >= 2) {
            $label = $names[0] . ' + ' . $names[1];
            $device['product_name'] = $label;
            $device['name'] = $label;
        }

        if (count($types) > 1 && count($images) !== 1) {
            $device['device_type'] = 'dual';
            $device['devicetype'] = 'dual';
        }

        return self::withDualPageCopy($device, $components);
    }

    /**
     * Keep each model's own brand logo. A shared parent logo is used only when that model has none.
     *
     * @param array<string, mixed> $device
     * @param array<int, mixed> $components
     * @return array<int, array<string, mixed>>
     */
    private static function attachComponentBrandLogos(array $device, array $components): array
    {
        $parentBrand = strtolower(trim((string) ($device['brand_name'] ?? $device['brandName'] ?? '')));
        $parentLogo = trim((string) ($device['brand_logo'] ?? $device['brandLogo'] ?? ''));
        $ready = array();
        foreach ($components as $component) {
            if (!is_array($component)) {
                continue;
            }
            $logo = trim((string) ($component['brand_logo'] ?? $component['brandLogo'] ?? ''));
            $brand = strtolower(trim((string) ($component['brand'] ?? $component['brand_name'] ?? '')));
            if ($logo === '' && $parentLogo !== '' && ($brand === '' || $parentBrand === '' || $brand === $parentBrand)) {
                $logo = $parentLogo;
            }
            $component['brand_logo'] = $logo;
            $component['is_dual'] = false;
            $component['model_type'] = 'normal';
            $ready[] = $component;
        }

        return $ready;
    }

    /**
     * Dual-page header uses the same labels as the model cards.
     *
     * @param array<string, mixed> $device
     * @param array<int, mixed> $components
     * @return array<string, mixed>
     */
    private static function withDualPageCopy(array $device, array $components): array
    {
        $labels = array();
        $online = 0;
        $count = 0;
        foreach ($components as $component) {
            if (!is_array($component)) {
                continue;
            }
            $count++;
            if (!empty($component['online'])) {
                $online++;
            }
            $label = trim((string) ($component['description'] ?? ''));
            if ($label === '') {
                $label = trim((string) ($component['model_name'] ?? ''));
            }
            if ($label === '') {
                $label = trim((string) ($component['slot_label'] ?? ''));
            }
            if ($label !== '' && !in_array($label, $labels, true)) {
                $labels[] = $label;
            }
        }

        $title = '';
        if (count($labels) >= 2) {
            $title = $labels[0] . ' + ' . $labels[1];
        } elseif (count($labels) === 1) {
            $title = $labels[0];
        }
        if ($title === '') {
            $title = trim((string) ($device['product_name'] ?? $device['name'] ?? ''));
        }
        if ($title === '') {
            $title = 'Dual model';
        }

        $device['dual_components'] = array_values(array_filter($components, 'is_array'));
        $device['dual_page_title'] = $title;
        $device['dual_page_summary'] = $count . ($count === 1 ? ' model · ' : ' models · ') . $online . ' online';

        return $device;
    }

    /**
     * @param array<int, mixed> $components
     * @param array<int, string> $keys
     * @return array<int, string>
     */
    private static function uniqueComponentTexts(array $components, array $keys): array
    {
        $values = array();
        $seen = array();
        foreach ($components as $component) {
            if (!is_array($component)) {
                continue;
            }
            $text = '';
            foreach ($keys as $key) {
                $candidate = trim((string) ($component[$key] ?? ''));
                if ($candidate === '' || strcasecmp($candidate, 'null') === 0 || strcasecmp($candidate, 'device') === 0) {
                    continue;
                }
                $text = $candidate;
                break;
            }
            if ($text === '') {
                continue;
            }
            $identity = self::visualKey($text);
            if ($identity === '' || isset($seen[$identity])) {
                continue;
            }
            $seen[$identity] = true;
            $values[] = $text;
        }

        return $values;
    }

    private static function visualKey(string $value): string
    {
        $path = parse_url($value, PHP_URL_PATH);
        if (is_string($path) && $path !== '') {
            $value = $path;
        }
        $value = strtolower(trim($value));
        $value = preg_replace('/\s+/', '', $value);
        $value = is_string($value) ? trim($value, '/') : '';

        return is_string($value) ? $value : '';
    }

    /**
     * Home-card title for a hardware pair: the two model labels.
     *
     * @param array<int, array<string, mixed>> $components
     */
    private static function hardwareCardTitle(array $components): string
    {
        $labels = array();
        foreach ($components as $component) {
            if (!is_array($component)) {
                continue;
            }
            $label = trim((string) ($component['model_name'] ?? ''));
            if ($label === '' || strcasecmp($label, 'device') === 0) {
                $label = trim((string) ($component['description'] ?? ''));
            }
            if ($label === '' || in_array($label, $labels, true)) {
                continue;
            }
            $labels[] = $label;
            if (count($labels) === 2) {
                break;
            }
        }

        return count($labels) >= 2 ? $labels[0] . ' + ' . $labels[1] : '';
    }

    /**
     * Use a component model photo when the paired card has none.
     *
     * @param array<string, mixed> $device
     * @param array<int, array<string, mixed>> $components
     * @return array<string, mixed>
     */
    private static function fillImageFromComponents(array $device, array $components): array
    {
        $current = trim((string) ($device['product_image'] ?? $device['productImage'] ?? ''));
        if ($current !== '') {
            return $device;
        }

        foreach ($components as $component) {
            if (!is_array($component)) {
                continue;
            }
            $logo = trim((string) ($component['model_logo'] ?? ''));
            if ($logo === '') {
                continue;
            }
            if (!preg_match('#^https?://#i', $logo) && strpos($logo, '/') === false) {
                $logo = 'files/model_logo/' . $logo;
            }
            $url = IotDeviceNormalizer::assetUrl($logo);
            if ($url === '') {
                continue;
            }
            $device['product_image'] = $url;
            $device['productImage'] = $url;
            break;
        }

        return $device;
    }

    /**
     * @param array<int, array<string, mixed>> $members
     * @param array<string, array<string, mixed>> $vendorMap
     * @return array<int, array<string, mixed>>
     */
    private static function buildHardwareComponents(array $members, array $vendorMap): array
    {
        $components = array();
        $slot = 1;
        $seen = array();

        foreach ($members as $member) {
            if (!is_array($member)) {
                continue;
            }
            $nodeId = trim((string) ($member['node_id'] ?? ''));
            $nodeKey = self::nodeKey($nodeId);
            if ($nodeKey === '' || isset($seen[$nodeKey])) {
                continue;
            }
            $seen[$nodeKey] = true;

            $modelName = trim((string) ($member['model_name'] ?? $member['modelName'] ?? ''));
            $modelNumber = trim((string) ($member['model_number'] ?? $member['modelNumber'] ?? ''));
            $modelNo = $modelNumber !== '' ? $modelNumber : $modelName;
            $label = trim((string) ($member['product_name'] ?? $member['name'] ?? ''));
            if ($label === '') {
                $label = $modelName !== '' ? $modelName : ($modelNo !== '' ? $modelNo : 'Device');
            }

            $vendor = self::matchVendorProduct($member, $vendorMap);
            $componentId = (int) ($vendor['id'] ?? 0);
            if ($componentId <= 0) {
                $componentId = (int) ($member['product_id'] ?? $member['id'] ?? 0);
            }

            $brand = trim((string) ($member['brand_name'] ?? $member['brandName'] ?? $member['vendor_name'] ?? ''));
            if ($brand === '' && is_array($vendor)) {
                $brand = trim((string) ($vendor['brand'] ?? ''));
            }
            $brandLogo = trim((string) ($member['brand_logo'] ?? $member['brandLogo'] ?? ''));
            $logo = trim((string) ($member['product_image'] ?? $member['productImage'] ?? ''));
            if ($logo === '' && is_array($vendor)) {
                $logo = trim((string) ($vendor['model_logo'] ?? ''));
            }

            $uiPath = '';
            if ($componentId > 0 && $modelNo !== '') {
                $uiPath = 'items/view_page_ui/' . $componentId
                    . '?modelno=' . rawurlencode($modelNo)
                    . ($nodeId !== '' ? '&node_id=' . rawurlencode($nodeId) : '');
            } elseif ($componentId > 0) {
                $uiPath = 'items/view_page_ui/' . $componentId
                    . ($nodeId !== '' ? '?node_id=' . rawurlencode($nodeId) : '');
            }

            $online = !empty($member['online']) || IotDeviceNormalizer::isOnline($member['internet'] ?? ($member['status'] ?? null));
            $power = !empty($member['powerOn']) || !empty($member['power']) || IotDeviceNormalizer::isPowerOn($member['power'] ?? null);
            $slotLabel = 'Model ' . $slot;
            $components[] = array(
                'id' => $componentId > 0 ? $componentId : $slot,
                'slot_no' => $slot,
                'slot_label' => $slotLabel,
                'node_id' => $nodeId,
                'model_name' => $modelName !== '' ? $modelName : $label,
                'model_number' => $modelNumber,
                'brand' => $brand,
                'brand_logo' => $brandLogo,
                'is_dual' => false,
                'model_type' => 'normal',
                'category' => trim((string) ($member['device_type'] ?? $member['devicetype'] ?? '')),
                'description' => $label,
                'model_logo' => $logo,
                'online' => $online,
                'status' => $online ? 'Online' : 'Offline',
                'power' => $power,
                'ui_path' => $uiPath,
                'source' => 'hardware',
            );
            $slot++;
        }

        return self::ensureDistinctComponentLabels($components);
    }

    /**
     * When peers share the same model_name/number, make selection-card titles unique.
     *
     * @param array<int, array<string, mixed>> $components
     * @return array<int, array<string, mixed>>
     */
    private static function ensureDistinctComponentLabels(array $components): array
    {
        if (count($components) < 2) {
            return $components;
        }

        $titleCounts = array();
        foreach ($components as $component) {
            if (!is_array($component)) {
                continue;
            }
            $title = strtolower(trim((string) ($component['description'] ?? $component['model_name'] ?? '')));
            if ($title === '') {
                $title = strtolower(trim((string) ($component['model_number'] ?? '')));
            }
            if ($title === '') {
                continue;
            }
            $titleCounts[$title] = ($titleCounts[$title] ?? 0) + 1;
        }

        foreach ($components as $index => $component) {
            if (!is_array($component)) {
                continue;
            }
            $slotNo = (int) ($component['slot_no'] ?? ($index + 1));
            $slotLabel = trim((string) ($component['slot_label'] ?? ''));
            if ($slotLabel === '') {
                $slotLabel = 'Model ' . $slotNo;
                $components[$index]['slot_label'] = $slotLabel;
            }

            $base = trim((string) ($component['description'] ?? ''));
            if ($base === '') {
                $base = trim((string) ($component['model_name'] ?? ''));
            }
            if ($base === '') {
                $base = trim((string) ($component['model_number'] ?? ''));
            }
            if ($base === '') {
                $base = $slotLabel;
            }

            $key = strtolower($base);
            $needsDistinct = ($titleCounts[$key] ?? 0) > 1;
            if ($needsDistinct) {
                $nodeId = trim((string) ($component['node_id'] ?? ''));
                $suffix = $nodeId !== '' ? strtoupper(substr($nodeId, -4)) : (string) $slotNo;
                $components[$index]['description'] = $slotLabel . ' · ' . $base . ' · ' . $suffix;
            } elseif ($base === $slotLabel) {
                $components[$index]['description'] = $slotLabel;
            } else {
                $components[$index]['description'] = $base;
            }
        }

        return $components;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function loadPeerDevice(\mysqli $db, string $peerNodeId): ?array
    {
        $peerNodeId = trim($peerNodeId);
        if ($peerNodeId === '') {
            return null;
        }

        $columns = self::columnSet($db, 'efactorproduct');
        if (!isset($columns['node_id'])) {
            return null;
        }

        $select = array('id', 'node_id', 'user_id', 'name', 'device_type', 'vendor_name', 'internet', 'power');
        foreach (array('model_name', 'model_number', 'brand_logo', 'dual_mode', 'dual_id', 'module_type') as $col) {
            if (isset($columns[$col])) {
                $select[] = $col;
            }
        }

        $sql = 'SELECT `' . implode('`, `', $select) . '`
                FROM `efactorproduct`
                WHERE LOWER(TRIM(`node_id`)) = LOWER(?)
                ORDER BY `id` DESC
                LIMIT 1';
        $stmt = $db->prepare($sql);
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('s', $peerNodeId);
        if (!$stmt->execute()) {
            $stmt->close();
            return null;
        }
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $stmt->close();
        if (!is_array($row)) {
            return null;
        }

        return IotDeviceNormalizer::fromRow($row);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function loadVendorProductMap(\mysqli $db): array
    {
        $columns = self::columnSet($db, 'vendorproducts');
        if (!isset($columns['id'])) {
            return array();
        }

        $nameColumn = $columns['modelname'] ?? ($columns['model_name'] ?? null);
        $numberColumn = $columns['modelno'] ?? ($columns['model_number'] ?? $nameColumn);
        if ($nameColumn === null || $numberColumn === null) {
            return array();
        }

        $select = array(
            '`id`',
            '`' . $nameColumn . '` AS modelname',
            '`' . $numberColumn . '` AS modelno',
        );
        if (isset($columns['brand'])) {
            $select[] = '`brand`';
        }
        if (isset($columns['model_logo'])) {
            $select[] = '`model_logo`';
        }
        if (isset($columns['model_type'])) {
            $select[] = '`model_type`';
        }

        $sql = 'SELECT ' . implode(', ', $select) . ' FROM `vendorproducts`';
        if (isset($columns['model_type'])) {
            $sql .= ' WHERE (`model_type` IS NULL OR LOWER(TRIM(`model_type`)) = \'normal\')';
        }
        $result = $db->query($sql);
        if (!$result) {
            return array();
        }

        $map = array();
        while ($row = $result->fetch_assoc()) {
            foreach (array('modelno', 'modelname') as $field) {
                $key = self::key($row[$field] ?? '');
                if ($key !== '' && !isset($map[$key])) {
                    $map[$key] = $row;
                }
            }
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $device
     * @param array<string, array<string, mixed>> $vendorMap
     * @return array<string, mixed>|null
     */
    private static function matchVendorProduct(array $device, array $vendorMap): ?array
    {
        foreach (array('model_number', 'modelNumber', 'model_no', 'model_name', 'modelName', 'model_id', 'name', 'product_name') as $field) {
            $key = self::key($device[$field] ?? '');
            if ($key !== '' && isset($vendorMap[$key])) {
                return $vendorMap[$key];
            }
        }

        return null;
    }

    private static function tableReady(\mysqli $db): bool
    {
        $components = $db->query("SHOW TABLES LIKE 'vendorproduct_components'");
        if (!$components || $components->num_rows < 1) {
            return false;
        }
        $column = $db->query("SHOW COLUMNS FROM `vendorproducts` LIKE 'model_type'");

        return $column && $column->num_rows > 0;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function loadDualProducts(\mysqli $db): array
    {
        $columns = self::columnSet($db, 'vendorproducts');
        if (!isset($columns['id'], $columns['model_type'])) {
            return array();
        }
        $nameColumn = $columns['modelname'] ?? ($columns['model_name'] ?? null);
        $numberColumn = $columns['modelno'] ?? ($columns['model_number'] ?? $nameColumn);
        if ($nameColumn === null || $numberColumn === null) {
            return array();
        }

        $sql = 'SELECT `id`, `' . $nameColumn . '` AS modelname, `' . $numberColumn . '` AS modelno
                FROM `vendorproducts`
                WHERE LOWER(TRIM(`model_type`)) = \'dual\'';
        $result = $db->query($sql);
        if (!$result) {
            return array();
        }

        $rows = array();
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param array<string, array<string, mixed>> $byKey
     * @param array<string, mixed> $device
     * @return array<string, mixed>|null
     */
    private static function matchDevice(array $device, array $byKey): ?array
    {
        foreach (array('model_number', 'modelNumber', 'model_no', 'model_name', 'modelName', 'model_id') as $field) {
            $key = self::key($device[$field] ?? '');
            if ($key !== '' && isset($byKey[$key])) {
                return $byKey[$key];
            }
        }

        return null;
    }

    /**
     * @param array<int, int> $dualIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    private static function loadComponents(\mysqli $db, array $dualIds): array
    {
        $dualIds = array_values(array_unique(array_filter(array_map('intval', $dualIds))));
        if ($dualIds === array()) {
            return array();
        }

        $productColumns = self::columnSet($db, 'vendorproducts');
        $linkColumns = self::columnSet($db, 'vendorproduct_components');
        if (!isset($linkColumns['dual_vendorproduct_id'], $linkColumns['component_vendorproduct_id'], $productColumns['id'])) {
            return array();
        }

        $nameColumn = $productColumns['modelname'] ?? ($productColumns['model_name'] ?? null);
        $numberColumn = $productColumns['modelno'] ?? ($productColumns['model_number'] ?? $nameColumn);
        if ($nameColumn === null || $numberColumn === null) {
            return array();
        }

        $select = array(
            'c.`dual_vendorproduct_id`',
            'c.`component_vendorproduct_id` AS id',
            isset($linkColumns['slot_no']) ? 'c.`slot_no`' : '0 AS slot_no',
            'v.`' . $nameColumn . '` AS model_name',
            'v.`' . $numberColumn . '` AS model_number',
        );
        foreach (array('model_logo', 'brand', 'category', 'description') as $column) {
            if (isset($productColumns[$column])) {
                $select[] = 'v.`' . $productColumns[$column] . '` AS `' . $column . '`';
            }
        }

        $idList = implode(',', $dualIds);
        $sql = 'SELECT ' . implode(', ', $select) . '
                FROM `vendorproduct_components` c
                INNER JOIN `vendorproducts` v ON v.`id` = c.`component_vendorproduct_id`
                WHERE c.`dual_vendorproduct_id` IN (' . $idList . ')';
        if (isset($productColumns['model_type'])) {
            $sql .= ' AND (v.`model_type` IS NULL OR LOWER(TRIM(v.`model_type`)) = \'normal\')';
        }
        $sql .= isset($linkColumns['slot_no'])
            ? ' ORDER BY c.`dual_vendorproduct_id` ASC, c.`slot_no` ASC, v.`id` ASC'
            : ' ORDER BY c.`dual_vendorproduct_id` ASC, v.`id` ASC';

        $result = $db->query($sql);
        if (!$result) {
            return array();
        }

        $grouped = array();
        while ($row = $result->fetch_assoc()) {
            $dualId = (int) ($row['dual_vendorproduct_id'] ?? 0);
            if ($dualId <= 0) {
                continue;
            }
            $grouped[$dualId][] = array(
                'id' => (int) ($row['id'] ?? 0),
                'slot_no' => (int) ($row['slot_no'] ?? 0),
                'model_name' => trim((string) ($row['model_name'] ?? '')),
                'model_number' => trim((string) ($row['model_number'] ?? '')),
                'brand' => trim((string) ($row['brand'] ?? '')),
                'category' => trim((string) ($row['category'] ?? '')),
                'description' => trim((string) ($row['description'] ?? '')),
                'model_logo' => trim((string) ($row['model_logo'] ?? '')),
            );
        }

        return $grouped;
    }

    /**
     * @param array<int, array<string, mixed>> $components
     * @return array<int, array<string, mixed>>
     */
    private static function componentsForDevice(array $components, string $nodeId): array
    {
        $copies = array();
        foreach ($components as $component) {
            if (!is_array($component) || (int) ($component['id'] ?? 0) <= 0) {
                continue;
            }
            $modelNo = trim((string) ($component['model_number'] ?? ''));
            if ($modelNo === '') {
                $modelNo = trim((string) ($component['model_name'] ?? ''));
            }
            $component['ui_path'] = 'items/view_page_ui/' . (int) $component['id']
                . '?modelno=' . rawurlencode($modelNo)
                . ($nodeId !== '' ? '&node_id=' . rawurlencode($nodeId) : '');
            $component['node_id'] = $nodeId;
            $component['source'] = 'vendor';
            $slotNo = (int) ($component['slot_no'] ?? (count($copies) + 1));
            if ($slotNo <= 0) {
                $slotNo = count($copies) + 1;
            }
            $component['slot_no'] = $slotNo;
            if (trim((string) ($component['slot_label'] ?? '')) === '') {
                $component['slot_label'] = 'Model ' . $slotNo;
            }
            if (trim((string) ($component['description'] ?? '')) === '') {
                $component['description'] = trim((string) ($component['model_name'] ?? $modelNo));
            }
            if (!array_key_exists('online', $component)) {
                $component['online'] = false;
            }
            $component['online'] = !empty($component['online']);
            $component['status'] = !empty($component['online']) ? 'Online' : 'Offline';
            if (!array_key_exists('power', $component)) {
                $component['power'] = false;
            }
            $component['power'] = !empty($component['power']);
            $component['is_dual'] = false;
            $component['model_type'] = 'normal';
            if (!isset($component['brand_logo'])) {
                $component['brand_logo'] = '';
            }
            $copies[] = $component;
        }

        return self::ensureDistinctComponentLabels($copies);
    }

    /**
     * @return array<string, string>
     */
    private static function columnSet(\mysqli $db, string $table): array
    {
        $table = str_replace('`', '', $table);
        $result = $db->query('SHOW COLUMNS FROM `' . $table . '`');
        $set = array();
        if (!$result) {
            return $set;
        }
        while ($row = $result->fetch_assoc()) {
            $field = (string) ($row['Field'] ?? '');
            if ($field !== '') {
                $set[strtolower($field)] = $field;
            }
        }

        return $set;
    }

    /**
     * @param mixed $value
     */
    private static function key($value): string
    {
        $value = strtolower(trim((string) $value));
        $value = preg_replace('/\s+/', '', $value);
        $value = is_string($value) ? $value : '';
        if ($value === '' || $value === 'null') {
            return '';
        }

        return $value;
    }

    /**
     * @param mixed $value
     */
    private static function nodeKey($value): string
    {
        $value = strtolower(trim((string) $value));
        if ($value === '' || $value === 'null') {
            return '';
        }
        $plain = preg_replace('/^socket_/i', '', $value);

        return is_string($plain) && $plain !== '' ? $plain : $value;
    }

    private static function canonicalPairKey(string $a, string $b): string
    {
        $ka = self::nodeKey($a);
        $kb = self::nodeKey($b);
        if ($ka === '' || $kb === '') {
            return '';
        }
        if ($ka === $kb) {
            return '';
        }

        return $ka < $kb ? $ka . '|' . $kb : $kb . '|' . $ka;
    }
}
