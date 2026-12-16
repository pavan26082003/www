<?php

namespace App\Libraries;

/**
 * Marks IoT devices whose model is a dual vendor product and attaches
 * the linked normal models from vendorproduct_components.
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
            if (!self::tableReady($db)) {
                return $prepared;
            }

            $duals = self::loadDualProducts($db);
            if ($duals === array()) {
                return $prepared;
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
            foreach ($prepared as $index => $device) {
                if (!is_array($device)) {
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
                return $prepared;
            }

            $components = self::loadComponents($db, array_keys($dualIds));
            foreach ($matched as $index => $dual) {
                $device = $prepared[$index];
                $dualId = (int) $dual['id'];
                $nodeId = trim((string) ($device['node_id'] ?? ''));
                $device['is_dual'] = true;
                $device['model_type'] = 'dual';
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
                    );
                }
                $prepared[$index] = $device;
            }
        } catch (\Throwable $e) {
            return $prepared;
        }

        return $prepared;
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

        return $device;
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
            $copies[] = $component;
        }

        return $copies;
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
        if ($value === '' || $value === 'null') {
            return '';
        }

        return $value;
    }
}
