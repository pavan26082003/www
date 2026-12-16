<?php

namespace App\Services;

/**
 * Makes a V2 node config usable by the same app path that reads legacy test_nodes.
 *
 * The app matches page keys and field strings exactly (Page1.Operation, Status,
 * Field_description "Data", ui_type "Toggle Switch"). V2 rows store those
 * strings in lowercase and under Studio page titles, so controls never render
 * and status never polls. This pass rewrites the published config into that
 * contract without replacing a command byte the product already stored.
 */
class LegacyAppSchemaContract
{
    /**
     * @param array<int, array<string, mixed>> $nodeDetails
     * @return array<int, array<string, mixed>>
     */
    public static function alignNodeDetails(array $nodeDetails, $modelNo = '')
    {
        foreach ($nodeDetails as $index => $node) {
            if (!is_array($node) || !isset($node['config']) || !is_array($node['config'])) {
                continue;
            }
            $nodeDetails[$index]['config'] = self::alignConfig($node['config'], $modelNo);
        }

        return $nodeDetails;
    }

    /**
     * Last step for the Flutter schema. Repairs deviceConfig, the node copy,
     * and each control frame after later normalizer passes.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public static function alignSchema(array $schema, $modelNo = '')
    {
        $modelNo = trim((string) $modelNo);
        if ($modelNo === '') {
            $modelNo = trim((string) ($schema['meta']['app']['modelNo'] ?? ($schema['model_no'] ?? '')));
        }

        if (isset($schema['deviceConfig']) && is_array($schema['deviceConfig'])) {
            $schema['deviceConfig'] = self::alignConfig($schema['deviceConfig'], $modelNo);
        }
        foreach (['node_details', 'v2_node_details'] as $key) {
            if (!isset($schema[$key]) || !is_array($schema[$key])) {
                continue;
            }
            $schema[$key] = self::alignNodeDetails($schema[$key], $modelNo);
            if (isset($schema['deviceConfig']) && is_array($schema['deviceConfig']) && isset($schema[$key][0]) && is_array($schema[$key][0])) {
                $schema[$key][0]['config'] = $schema['deviceConfig'];
            }
        }
        if (isset($schema['deviceConfig']) && is_array($schema['deviceConfig'])) {
            if (isset($schema['state']['device']) && is_array($schema['state']['device'])) {
                $schema['state']['device']['config'] = $schema['deviceConfig'];
            }
            if (isset($schema['deviceState']) && is_array($schema['deviceState'])) {
                $schema['deviceState']['config'] = $schema['deviceConfig'];
            }
        }

        $schema = self::renameSchemaPageLabels($schema);

        if (isset($schema['controls']) && is_array($schema['controls'])) {
            foreach ($schema['controls'] as $index => $control) {
                if (!is_array($control) || !isset($control['deviceFrame']) || !is_array($control['deviceFrame'])) {
                    continue;
                }
                $schema['controls'][$index]['deviceFrame'] = self::alignFrame($control['deviceFrame']);
            }
        }

        return $schema;
    }

    /**
     * Studio titles (jp.test, Status.operation) become the page keys the app opens.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public static function renameSchemaPageLabels(array $schema)
    {
        $names = [];
        if (isset($schema['controls']) && is_array($schema['controls'])) {
            foreach ($schema['controls'] as $control) {
                if (is_array($control)) {
                    $names[] = (string) ($control['pageName'] ?? '');
                }
            }
        }
        if (isset($schema['deviceConfig']['devices'][0]['pages']) && is_array($schema['deviceConfig']['devices'][0]['pages'])) {
            foreach (array_keys($schema['deviceConfig']['devices'][0]['pages']) as $pageName) {
                $names[] = (string) $pageName;
            }
        }
        $map = self::canonicalPageMap($names);
        if ($map === []) {
            return $schema;
        }

        if (isset($schema['controls']) && is_array($schema['controls'])) {
            foreach ($schema['controls'] as $index => $control) {
                if (!is_array($control)) {
                    continue;
                }
                $current = trim((string) ($control['pageName'] ?? ''));
                if ($current !== '' && isset($map[$current])) {
                    $schema['controls'][$index]['pageName'] = $map[$current];
                }
            }
        }

        if (isset($schema['pages']) && is_array($schema['pages'])) {
            foreach ($schema['pages'] as $index => $page) {
                if (!is_array($page)) {
                    continue;
                }
                $title = trim((string) ($page['title'] ?? ($page['pageName'] ?? '')));
                if ($title !== '' && isset($map[$title])) {
                    $schema['pages'][$index]['title'] = $map[$title];
                    $schema['pages'][$index]['pageName'] = $map[$title];
                }
            }
        }

        return $schema;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function alignConfig(array $config, $modelNo = '')
    {
        $modelNo = trim((string) $modelNo);
        if (!isset($config['devices'][0]) || !is_array($config['devices'][0])) {
            return $config;
        }

        $device = $config['devices'][0];
        $pages = isset($device['pages']) && is_array($device['pages']) ? $device['pages'] : [];
        $pages = self::renamePageSet($pages);

        foreach ($pages as $pageName => $entries) {
            if (!is_array($entries)) {
                continue;
            }
            foreach ($entries as $index => $entry) {
                if (!is_array($entry) || !isset($entry['frame']) || !is_array($entry['frame'])) {
                    continue;
                }
                $pages[$pageName][$index]['frame'] = self::alignFrame($entry['frame']);
            }
        }

        $pages = self::reshapeStatusUtilityFrames($pages);
        $pages = self::armGetStatusFrames($pages);
        $pages = self::ensureDeviceCommunication($pages);
        $pages = self::ensureFanWriteFrames($pages, $modelNo, $device);
        $pages = self::ensureOperationGetStatus($pages);
        $pages = self::orderPages($pages);
        $pages = self::assignUniqueUiIds($pages);

        $device['pages'] = $pages;
        $device['total_pages'] = (string) max(1, count($pages));
        $device = self::alignDeviceIdentity($device, $config, $modelNo);
        $config['devices'][0] = $device;
        $config['info'] = self::alignInfo(
            isset($config['info']) && is_array($config['info']) ? $config['info'] : [],
            $modelNo,
            $device
        );

        return $config;
    }

    /**
     * @param array<string, mixed> $frame
     * @return array<string, mixed>
     */
    public static function alignFrame(array $frame)
    {
        foreach (['commands', 'response', 'error'] as $bucket) {
            if (!isset($frame[$bucket]) || !is_array($frame[$bucket])) {
                $frame[$bucket] = [];
                continue;
            }
            foreach ($frame[$bucket] as $index => $field) {
                if (!is_array($field)) {
                    continue;
                }
                $frame[$bucket][$index] = self::alignField($field, $bucket);
            }
        }
        $frame['multiple_ui'] = self::flagTriple($frame['multiple_ui'] ?? ['false', 'false', 'false']);
        $frame['trigger_ui'] = self::flagTriple($frame['trigger_ui'] ?? ['false', 'false', 'false']);
        $frame['multiple_ui_by_source'] = [
            'command' => $frame['multiple_ui'][0],
            'response' => $frame['multiple_ui'][1],
            'error' => $frame['multiple_ui'][2],
        ];

        return $frame;
    }

    /**
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    private static function alignField(array $field, $bucket)
    {
        $defaultName = trim((string) ($field['default_name'] ?? ''));
        $description = trim((string) ($field['Field_description'] ?? ($field['field_description'] ?? '')));
        $role = self::protocolRole($description !== '' ? $description : $defaultName);
        if ($role !== null) {
            $field['Field_description'] = $role;
            if (self::protocolRole($defaultName) !== null) {
                $field['default_name'] = $role;
            }
        } elseif ($description !== '') {
            $field['Field_description'] = $description;
        }

        $ui = self::canonicalUiType((string) ($field['ui_type'] ?? ''), (string) ($field['default_name'] ?? ''));
        $field['ui_type'] = $ui;
        $descriptionNow = strtolower(trim((string) ($field['Field_description'] ?? '')));
        $nameNow = strtolower(trim((string) ($field['default_name'] ?? '')));
        if ($ui !== '' && strcasecmp($ui, 'None') !== 0 && ($descriptionNow === '' || $descriptionNow === $nameNow)) {
            $field['Field_description'] = 'Data';
            $descriptionNow = 'data';
        }

        if (isset($field['type']) && is_string($field['type']) && trim($field['type']) !== '') {
            $typeKey = strtolower(trim($field['type']));
            if ($typeKey === 'range value') {
                $field['type'] = 'Range Value';
            } elseif ($typeKey === 'fixed value') {
                $field['type'] = 'Fixed Value';
            }
        }

        if (isset($field['ui_description']) && is_string($field['ui_description'])) {
            $access = strtolower(trim($field['ui_description']));
            if ($access === 'read/write' || $access === 'read / write') {
                $field['ui_description'] = 'Read/Write';
            } elseif ($access === 'read') {
                $field['ui_description'] = 'Read';
            } elseif ($access === 'write') {
                $field['ui_description'] = 'Write';
            }
        }

        $descriptionNow = strtolower(trim((string) ($field['Field_description'] ?? '')));
        $isControl = $ui !== 'None' && $ui !== '';
        if ($bucket === 'command' && $descriptionNow === 'data' && $isControl) {
            $accessNow = strtolower(trim((string) ($field['ui_description'] ?? '')));
            if ($accessNow === '' || $accessNow === 'read') {
                $field['ui_description'] = 'Read/Write';
            }
        }

        $field = self::alignChoiceLists($field);
        $field = self::expandSmallSliderRange($field);

        return $field;
    }

    /**
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    private static function alignChoiceLists(array $field)
    {
        $labels = isset($field['asperui']) && is_array($field['asperui']) ? array_values($field['asperui']) : null;
        $values = isset($field['asperui_values']) && is_array($field['asperui_values']) ? array_values($field['asperui_values']) : null;
        if ($labels === null || count($labels) < 2) {
            return $field;
        }
        $serial = [];
        for ($i = 0; $i < count($labels); $i++) {
            $serial[] = str_pad(strtoupper(dechex($i)), 2, '0', STR_PAD_LEFT);
        }
        $sno = isset($field['sno_asperui']) && is_array($field['sno_asperui']) ? array_values($field['sno_asperui']) : [];
        if (count($sno) !== count($labels)) {
            $field['sno_asperui'] = $serial;
        }
        if ($values !== null && count($values) !== count($labels) && count($values) > 0 && count($values) < count($labels)) {
            // Keep a parallel wire list. A single leftover value is not a map.
            if (count($values) === 1) {
                $field['asperui_values'] = $values;
            }
        }

        return $field;
    }

    /**
     * Speed-style sliders published with one fake option and a real 1..5 range.
     *
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    private static function expandSmallSliderRange(array $field)
    {
        $ui = strtolower(trim((string) ($field['ui_type'] ?? '')));
        if ($ui !== 'slider') {
            return $field;
        }
        $minRaw = $field['display_value']['min'] ?? '';
        $maxRaw = $field['display_value']['max'] ?? '';
        if ($minRaw === '' || $maxRaw === '' || !is_numeric($minRaw) || !is_numeric($maxRaw)) {
            return $field;
        }
        $min = (int) $minRaw;
        $max = (int) $maxRaw;
        if ($max <= $min || ($max - $min) > 16) {
            $labels = isset($field['asperui']) && is_array($field['asperui']) ? $field['asperui'] : [];
            $values = isset($field['asperui_values']) && is_array($field['asperui_values']) ? $field['asperui_values'] : [];
            if (count($labels) === 1 && count($values) === 1 && (string) $labels[0] !== (string) $values[0]) {
                $field['asperui'] = [];
                $field['asperui_values'] = [];
                $field['sno_asperui'] = [];
            }

            return $field;
        }

        $labels = isset($field['asperui']) && is_array($field['asperui']) ? $field['asperui'] : [];
        $span = $max - $min + 1;
        if (count($labels) >= $span) {
            return $field;
        }

        $newLabels = [];
        $newValues = [];
        $newSno = [];
        for ($n = $min; $n <= $max; $n++) {
            $newLabels[] = (string) $n;
            $newValues[] = str_pad(strtoupper(dechex($n)), 2, '0', STR_PAD_LEFT);
            $newSno[] = str_pad(strtoupper(dechex($n - $min)), 2, '0', STR_PAD_LEFT);
        }
        $field['asperui'] = $newLabels;
        $field['asperui_values'] = $newValues;
        $field['sno_asperui'] = $newSno;
        if (!isset($field['slider_step_value']) || $field['slider_step_value'] === '' || $field['slider_step_value'] === null) {
            $field['slider_step_value'] = 1;
        }

        return $field;
    }

    /**
     * @param array<string, array<int, array<string, mixed>>> $pages
     * @return array<string, array<int, array<string, mixed>>>
     */
    private static function reshapeStatusUtilityFrames(array $pages)
    {
        if (!isset($pages['Status']) || !is_array($pages['Status'])) {
            return $pages;
        }
        foreach ($pages['Status'] as $index => $entry) {
            if (!is_array($entry) || !isset($entry['frame']['name'])) {
                continue;
            }
            $name = strtolower(trim((string) $entry['frame']['name']));
            if ($name === 'send data') {
                $pages['Status'][$index]['frame'] = self::utilityFrame('Send Data', 'Send Data', 'Enter Text', '01', 2);
            } elseif ($name === 'display log') {
                $pages['Status'][$index]['frame'] = self::utilityFrame('Display Log', 'DisplayLog', 'Button', '', 1);
            } elseif ($name === 'display') {
                $pages['Status'][$index]['frame'] = self::utilityFrame('Display', 'Display', 'console', '00', 2);
            }
        }

        return $pages;
    }

    /**
     * @param array<string, array<int, array<string, mixed>>> $pages
     * @return array<string, array<int, array<string, mixed>>>
     */
    private static function armGetStatusFrames(array $pages)
    {
        foreach ($pages as $pageName => $entries) {
            if (!is_array($entries)) {
                continue;
            }
            foreach ($entries as $index => $entry) {
                $frame = isset($entry['frame']) && is_array($entry['frame']) ? $entry['frame'] : null;
                if ($frame === null || !self::frameIsGetStatus($frame)) {
                    continue;
                }
                $hasResponse = isset($frame['response']) && is_array($frame['response']) && $frame['response'] !== [];
                $frame['trigger_ui'] = ['true', 'false', 'false'];
                $frame['multiple_ui'] = $hasResponse ? ['false', 'true', 'false'] : ['false', 'false', 'false'];
                $frame['multiple_ui_by_source'] = [
                    'command' => $frame['multiple_ui'][0],
                    'response' => $frame['multiple_ui'][1],
                    'error' => $frame['multiple_ui'][2],
                ];
                $commands = isset($frame['commands']) && is_array($frame['commands']) ? $frame['commands'] : [];
                foreach ($commands as $cmdIndex => $field) {
                    if (!is_array($field)) {
                        continue;
                    }
                    $role = strtolower(trim((string) ($field['Field_description'] ?? '')));
                    $ui = strtolower(trim((string) ($field['ui_type'] ?? '')));
                    $bytes = (int) ($field['no_of_bytes'] ?? 0);
                    if ($role === 'trigger' || $bytes === 0 || $ui === 'button' || $ui === 'text') {
                        if ($role !== 'data' || $bytes === 0) {
                            $commands[$cmdIndex]['Field_description'] = 'Trigger';
                            $commands[$cmdIndex]['default_name'] = 'Trigger';
                            $commands[$cmdIndex]['ui_type'] = 'Button';
                            $commands[$cmdIndex]['no_of_bytes'] = 0;
                            $commands[$cmdIndex]['byte_start_position'] = 0;
                            $commands[$cmdIndex]['value'] = '';
                            if (!isset($commands[$cmdIndex]['asperui_value'])
                                || $commands[$cmdIndex]['asperui_value'] === null
                                || $commands[$cmdIndex]['asperui_value'] === ''
                            ) {
                                $commands[$cmdIndex]['asperui_value'] = '0';
                            }
                            $commands[$cmdIndex]['local_control'] = 'enable';
                            $commands[$cmdIndex]['ui_description'] = 'Read/Write';
                        }
                    }
                }
                $frame['commands'] = $commands;
                $pages[$pageName][$index]['frame'] = $frame;
            }
        }

        return $pages;
    }

    /**
     * @param array<string, array<int, array<string, mixed>>> $pages
     * @return array<string, array<int, array<string, mixed>>>
     */
    private static function ensureOperationGetStatus(array $pages)
    {
        // Do not invent Page1.Operation when Studio never linked it. Creating that
        // page made the app show a second screen with the same Status controls.
        if (!isset($pages['Page1.Operation']) || !is_array($pages['Page1.Operation'])) {
            return $pages;
        }
        foreach ($pages['Page1.Operation'] as $entry) {
            $frame = isset($entry['frame']) && is_array($entry['frame']) ? $entry['frame'] : null;
            if ($frame !== null && self::frameIsGetStatus($frame)) {
                return $pages;
            }
        }

        $source = null;
        foreach ($pages as $entries) {
            if (!is_array($entries)) {
                continue;
            }
            foreach ($entries as $entry) {
                $frame = isset($entry['frame']) && is_array($entry['frame']) ? $entry['frame'] : null;
                if ($frame !== null && self::frameIsGetStatus($frame)) {
                    $source = $frame;
                    break 2;
                }
            }
        }
        if ($source === null) {
            $source = self::wrapFrame('Get status', [
                self::protocolSlot('CommandId', 'A1', 1),
                self::protocolSlot('Function Code', 'E7', 2),
                self::protocolSlot('Terminator', '0A', 3),
            ], [], ['true', 'false', 'false']);
        }

        $source['name'] = 'Get status';
        $source['trigger_ui'] = ['true', 'false', 'false'];
        $hasResponse = isset($source['response']) && is_array($source['response']) && $source['response'] !== [];
        $source['multiple_ui'] = $hasResponse ? ['false', 'true', 'false'] : ['false', 'false', 'false'];
        $source['multiple_ui_by_source'] = [
            'command' => $source['multiple_ui'][0],
            'response' => $source['multiple_ui'][1],
            'error' => $source['multiple_ui'][2],
        ];
        $commands = isset($source['commands']) && is_array($source['commands']) ? $source['commands'] : [];
        $hasTrigger = false;
        foreach ($commands as $index => $field) {
            if (!is_array($field)) {
                continue;
            }
            if (strtolower(trim((string) ($field['Field_description'] ?? ''))) === 'trigger' || (int) ($field['no_of_bytes'] ?? 1) === 0) {
                $commands[$index]['Field_description'] = 'Trigger';
                $commands[$index]['default_name'] = 'Trigger';
                $commands[$index]['ui_type'] = 'Auto Trigger with Timer';
                // Zero-width on the wire; timer seed stays in asperui_value (not 0A).
                $commands[$index]['value'] = '';
                $commands[$index]['asperui_value'] = '0';
                $commands[$index]['no_of_bytes'] = 0;
                $commands[$index]['byte_start_position'] = 0;
                $commands[$index]['local_control'] = 'enable';
                $commands[$index]['ui_description'] = 'Read/Write';
                $hasTrigger = true;
            }
        }
        if (!$hasTrigger) {
            $commands[] = [
                'default_name' => 'Trigger',
                'value' => '',
                'asperui_value' => '0',
                'Field_description' => 'Trigger',
                'no_of_bytes' => 0,
                'byte_start_position' => 0,
                'ui_type' => 'Auto Trigger with Timer',
                'local_control' => 'enable',
                'ui_description' => 'Read/Write',
            ];
        }
        $source['commands'] = $commands;
        $pages['Page1.Operation'][] = ['frame' => $source];

        return $pages;
    }

    /**
     * UART setup the legacy test_nodes payload always carries for this module.
     *
     * @param array<string, array<int, array<string, mixed>>> $pages
     * @return array<string, array<int, array<string, mixed>>>
     */
    private static function ensureDeviceCommunication(array $pages)
    {
        // Only fill UART frames when Device Communication was already linked /
        // published. Auto-creating it added an extra app page the Studio UI
        // never showed, so both pager buttons rendered the same Status controls.
        if (!isset($pages['Device Communication']) || !is_array($pages['Device Communication'])) {
            return $pages;
        }
        $existing = $pages['Device Communication'];
        $have = [];
        foreach ($existing as $entry) {
            $name = strtolower(trim((string) ($entry['frame']['name'] ?? '')));
            if ($name !== '') {
                $have[$name] = true;
            }
        }

        if (!isset($have['baudrate'])) {
            $existing[] = ['frame' => self::baudrateFrame()];
        }
        if (!isset($have['uart msg id'])) {
            $existing[] = ['frame' => self::enableFrame('Uart msg ID', 'D6', 'uartmsgid')];
        }
        if (!isset($have['error code'])) {
            $existing[] = ['frame' => self::enableFrame('Error Code', 'E3', 'errorcode')];
        }
        $pages['Device Communication'] = $existing;

        return $pages;
    }

    /**
     * Fan products that only publish Speed/Timer inside Get Status cannot be commanded.
     * Command bytes match the fan rows already stored in product_api (A1/C0 and A1/A6).
     *
     * @param array<string, mixed> $device
     * @param array<string, array<int, array<string, mixed>>> $pages
     * @return array<string, array<int, array<string, mixed>>>
     */
    private static function ensureFanWriteFrames(array $pages, $modelNo, array $device)
    {
        $type = strtolower((string) ($device['type'] ?? ''));
        $name = strtolower($modelNo . ' ' . (string) ($device['name'] ?? ''));
        if (strpos($name, 'fan') === false && strpos($type, 'fan') === false) {
            return $pages;
        }

        $known = [];
        foreach ($pages as $entries) {
            if (!is_array($entries)) {
                continue;
            }
            foreach ($entries as $entry) {
                $frameName = strtolower(trim((string) ($entry['frame']['name'] ?? '')));
                if ($frameName !== '') {
                    $known[$frameName] = true;
                }
            }
        }

        if (!isset($pages['Page1.Operation']) || !is_array($pages['Page1.Operation'])) {
            $pages['Page1.Operation'] = [];
        }

        if (!isset($known['speed']) && self::statusMentions($pages, 'speed')) {
            $pages['Page1.Operation'][] = ['frame' => self::speedFrame()];
        }
        if (!isset($known['timer']) && self::statusMentions($pages, 'timer')) {
            $pages['Page1.Operation'][] = ['frame' => self::timerFrame()];
        }

        return $pages;
    }

    /**
     * @param array<string, array<int, array<string, mixed>>> $pages
     */
    private static function statusMentions(array $pages, $needle)
    {
        $needle = strtolower($needle);
        foreach ($pages as $entries) {
            if (!is_array($entries)) {
                continue;
            }
            foreach ($entries as $entry) {
                $frame = isset($entry['frame']) && is_array($entry['frame']) ? $entry['frame'] : [];
                if (!self::frameIsGetStatus($frame)) {
                    continue;
                }
                foreach (['commands', 'response'] as $bucket) {
                    foreach ($frame[$bucket] ?? [] as $field) {
                        if (!is_array($field)) {
                            continue;
                        }
                        $name = strtolower(trim((string) ($field['default_name'] ?? '')));
                        if ($name === $needle) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, array<int, array<string, mixed>>> $pages
     * @return array<string, array<int, array<string, mixed>>>
     */
    private static function assignUniqueUiIds(array $pages)
    {
        $next = 1;
        foreach ($pages as $pageName => $entries) {
            if (!is_array($entries)) {
                continue;
            }
            foreach ($entries as $entryIndex => $entry) {
                if (!isset($entry['frame']) || !is_array($entry['frame'])) {
                    continue;
                }
                foreach (['commands', 'response', 'error'] as $bucket) {
                    if (!isset($pages[$pageName][$entryIndex]['frame'][$bucket]) || !is_array($pages[$pageName][$entryIndex]['frame'][$bucket])) {
                        continue;
                    }
                    foreach ($pages[$pageName][$entryIndex]['frame'][$bucket] as $fieldIndex => $field) {
                        if (!is_array($field)) {
                            continue;
                        }
                        $ui = trim((string) ($field['ui_type'] ?? 'None'));
                        if ($ui === '' || strcasecmp($ui, 'None') === 0) {
                            continue;
                        }
                        $pages[$pageName][$entryIndex]['frame'][$bucket][$fieldIndex]['ui_ids'] = $next;
                        $next++;
                    }
                }
            }
        }

        return $pages;
    }

    /**
     * @param array<string, mixed> $device
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function alignDeviceIdentity(array $device, array $config, $modelNo)
    {
        $modelNo = trim((string) $modelNo);
        $info = isset($config['info']) && is_array($config['info']) ? $config['info'] : [];
        $haystack = strtolower($modelNo . ' ' . (string) ($device['name'] ?? '') . ' ' . (string) ($info['model'] ?? '') . ' ' . (string) ($info['name'] ?? ''));
        $type = trim((string) ($device['type'] ?? ''));
        if (strpos($haystack, 'fan') !== false && ($type === '' || $type === 'efactor.device.' || stripos($type, 'mirror') !== false)) {
            $device['type'] = 'efactor.device.fan';
        }
        if ($modelNo !== '') {
            $currentName = trim((string) ($device['name'] ?? ''));
            if ($currentName === '' || stripos($currentName, $modelNo) === 0 || preg_match('/^[a-z]+_[0-9a-f]+$/i', $currentName)) {
                $device['name'] = $modelNo;
            }
        }
        $primary = '';
        foreach ($device['pages'] ?? [] as $entries) {
            if (!is_array($entries)) {
                continue;
            }
            foreach ($entries as $entry) {
                $frameName = trim((string) ($entry['frame']['name'] ?? ''));
                if (strcasecmp($frameName, 'power') === 0) {
                    $primary = $frameName;
                    break 2;
                }
            }
        }
        if ($primary !== '') {
            $device['primary'] = $primary;
        }

        return $device;
    }

    /**
     * @param array<string, mixed> $info
     * @param array<string, mixed> $device
     * @return array<string, mixed>
     */
    private static function alignInfo(array $info, $modelNo, array $device)
    {
        $modelNo = trim((string) $modelNo);
        if ($modelNo !== '') {
            $info['model'] = $modelNo;
            $currentName = trim((string) ($info['name'] ?? ''));
            if ($currentName === '' || stripos($currentName, $modelNo) === 0 || stripos($currentName, 'mirror') !== false) {
                $info['name'] = $modelNo;
            }
            $info['product'] = $info['name'];
        }
        if (($device['type'] ?? '') === 'efactor.device.fan' && isset($info['Video']) && is_string($info['Video'])) {
            $info['Video'] = preg_replace('/([?&]product=)mirror\b/i', '$1fan', $info['Video']);
        }
        if (!isset($info['type']) || $info['type'] === '') {
            $info['type'] = 'WIFI';
        }
        if (!isset($info['product_type']) || $info['product_type'] === '') {
            $info['product_type'] = 'IOT';
        }

        return $info;
    }

    /**
     * @param array<string, mixed> $frame
     */
    private static function frameIsGetStatus(array $frame)
    {
        $name = strtolower(trim((string) ($frame['name'] ?? '')));
        if ($name === 'get status' || $name === 'command get status') {
            return true;
        }
        $command = '';
        $function = '';
        foreach ($frame['commands'] ?? [] as $field) {
            if (!is_array($field)) {
                continue;
            }
            $role = self::protocolRole((string) ($field['Field_description'] ?? ($field['default_name'] ?? '')));
            $value = strtoupper(trim((string) ($field['value'] ?? '')));
            if ($role === 'CommandId') {
                $command = $value;
            } elseif ($role === 'Function Code') {
                $function = $value;
            }
        }

        return $command === 'A1' && $function === 'E7';
    }

    /**
     * @param array<int, string> $names
     * @return array<string, string>
     */
    private static function canonicalPageMap(array $names)
    {
        $map = [];
        $usedNumbers = [];
        $pending = [];
        foreach ($names as $name) {
            $name = trim((string) $name);
            if ($name === '' || isset($map[$name])) {
                continue;
            }
            $compact = strtolower((string) preg_replace('/\s+/', '', $name));
            if ($compact === 'status' || $compact === 'status.operation') {
                $map[$name] = 'Status';
                continue;
            }
            if ($compact === 'devicecommunication') {
                $map[$name] = 'Device Communication';
                continue;
            }
            if ($compact === 'configure.config') {
                $map[$name] = 'Configure.Config';
                continue;
            }
            if (preg_match('/^page(\d+)\.operation$/', $compact, $match)) {
                $number = (int) $match[1];
                $map[$name] = 'Page' . $number . '.Operation';
                $usedNumbers[$number] = true;
                continue;
            }
            $pending[] = $name;
        }
        $next = 1;
        foreach ($pending as $name) {
            while (isset($usedNumbers[$next])) {
                $next++;
            }
            $map[$name] = 'Page' . $next . '.Operation';
            $usedNumbers[$next] = true;
            $next++;
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $pages
     * @return array<string, mixed>
     */
    private static function renamePageSet(array $pages)
    {
        $map = self::canonicalPageMap(array_map('strval', array_keys($pages)));
        $renamed = [];
        foreach ($pages as $name => $entries) {
            $target = $map[(string) $name] ?? (string) $name;
            if (!isset($renamed[$target])) {
                $renamed[$target] = [];
            }
            if (is_array($entries)) {
                foreach ($entries as $entry) {
                    $renamed[$target][] = $entry;
                }
            }
        }

        return $renamed;
    }

    /**
     * @param array<string, mixed> $pages
     * @return array<string, mixed>
     */
    private static function orderPages(array $pages)
    {
        $ordered = [];
        $rank = [
            'Device Communication' => 10,
            'Configure.Config' => 30,
            'Status' => 40,
        ];
        uksort($pages, static function ($left, $right) use ($rank) {
            $leftRank = $rank[$left] ?? 20;
            $rightRank = $rank[$right] ?? 20;
            if ($leftRank === $rightRank) {
                return strcmp((string) $left, (string) $right);
            }

            return $leftRank <=> $rightRank;
        });
        foreach ($pages as $name => $entries) {
            $ordered[$name] = $entries;
        }

        return $ordered;
    }

    /**
     * @param mixed $flags
     * @return array{0:string,1:string,2:string}
     */
    private static function flagTriple($flags)
    {
        $values = [];
        if (is_array($flags)) {
            foreach ($flags as $flag) {
                $values[] = self::flagString($flag);
            }
        }
        while (count($values) < 3) {
            $values[] = 'false';
        }

        return [$values[0], $values[1], $values[2]];
    }

    /**
     * @param mixed $flag
     */
    private static function flagString($flag)
    {
        if (is_bool($flag)) {
            return $flag ? 'true' : 'false';
        }
        $text = strtolower(trim((string) $flag));

        return in_array($text, ['1', 'true', 'yes', 'on'], true) ? 'true' : 'false';
    }

    /**
     * @return string|null
     */
    private static function protocolRole($label)
    {
        $key = strtolower(trim((string) $label));
        $key = (string) preg_replace('/[^a-z0-9]+/', '', $key);
        $map = [
            'data' => 'Data',
            'trigger' => 'Trigger',
            'commandid' => 'CommandId',
            'functioncode' => 'Function Code',
            'terminator' => 'Terminator',
            'actionid' => 'ActionId',
        ];

        return $map[$key] ?? null;
    }

    private static function canonicalUiType($uiType, $defaultName)
    {
        $key = strtolower(trim($uiType));
        if ($key === 'text' && strcasecmp(trim($defaultName), 'Send Data') === 0) {
            return 'Enter Text';
        }
        $map = [
            '' => 'None',
            'none' => 'None',
            'toggle switch' => 'Toggle Switch',
            'toggle' => 'Toggle Switch',
            'switch' => 'Toggle Switch',
            'drop down' => 'Drop Down',
            'dropdown' => 'Drop Down',
            'slider' => 'Slider',
            'brightness slider' => 'Brightness Slider',
            'cct slider' => 'CCT Slider',
            'saturation slider' => 'Saturation Slider',
            'button' => 'Button',
            'text' => 'Text',
            'enter text' => 'Enter Text',
            'console' => 'console',
            'trigger' => 'Trigger',
            'auto trigger with timer' => 'Auto Trigger with Timer',
            'auto trigger timer' => 'Auto Trigger with Timer',
        ];

        return $map[$key] ?? $uiType;
    }

    /**
     * @return array<string, mixed>
     */
    private static function utilityFrame($frameName, $fieldName, $uiType, $value, $bytes)
    {
        return self::wrapFrame($frameName, [[
            'default_name' => $fieldName,
            'value' => $value,
            'asperui_value' => $value,
            'Field_description' => 'Data',
            'type' => 'Fixed Value',
            'data_type' => 'UnsignedInt',
            'no_of_bytes' => $bytes,
            'byte_start_position' => 1,
            'ui_type' => $uiType,
            'local_control' => 'enable',
            'ui_description' => $uiType === 'console' ? 'Read' : 'Read/Write',
            'display_value' => ['min' => '', 'max' => ''],
        ]], [], ['false', 'false', 'false']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function baudrateFrame()
    {
        return self::wrapFrame('BAUDRATE', [
            self::protocolSlot('CommandId', 'BC', 1),
            self::choiceField('baudrate', '35', '115200', 'Drop Down', 2, ['4800', '9600', '38400', '57600', '115200', '230400'], ['00', '01', '02', '03', '04', '05'], ['31', '32', '33', '34', '35', '36'], '', ''),
            self::protocolSlot('Terminator', '0A', 3),
        ], [], ['false', 'false', 'false']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function enableFrame($frameName, $commandId, $fieldName)
    {
        return self::wrapFrame($frameName, [
            self::protocolSlot('CommandId', $commandId, 1),
            self::choiceField($fieldName, '00', 'disable', 'Drop Down', 2, ['disable', 'enable'], ['00', '01'], ['00', '01'], '', ''),
            self::protocolSlot('Terminator', '0A', 3),
        ], [], ['false', 'false', 'false']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function speedFrame()
    {
        return self::wrapFrame('Speed', [
            self::protocolSlot('CommandId', 'A1', 1),
            self::protocolSlot('Function Code', 'C0', 2),
            self::choiceField('Speed', '01', '1', 'Slider', 3, ['1', '2', '3', '4', '5'], ['00', '01', '02', '03', '04'], ['01', '02', '03', '04', '05'], '01', '05'),
            self::protocolSlot('Terminator', '0A', 4),
        ], [], ['false', 'false', 'false']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function timerFrame()
    {
        $field = self::choiceField('Timer', '00', '0', 'Slider', 3, [], [], [], '0', '255');
        $field['asperui'] = [];
        $field['sno_asperui'] = [];
        $field['asperui_values'] = [];
        $field['slider_step_value'] = 1;

        return self::wrapFrame('Timer', [
            self::protocolSlot('CommandId', 'A1', 1),
            self::protocolSlot('Function Code', 'A6', 2),
            $field,
            self::protocolSlot('Terminator', '0A', 4),
        ], [], ['false', 'false', 'false']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function protocolSlot($name, $value, $position)
    {
        return [
            'default_name' => $name,
            'value' => $value,
            'asperui_value' => $value,
            'Field_description' => $name,
            'type' => 'Fixed Value',
            'data_type' => 'UnsignedInt',
            'no_of_bytes' => 1,
            'byte_start_position' => $position,
            'ui_type' => 'None',
            'local_control' => 'enable',
        ];
    }

    /**
     * @param array<int, string> $labels
     * @param array<int, string> $sno
     * @param array<int, string> $values
     * @return array<string, mixed>
     */
    private static function choiceField($name, $value, $display, $uiType, $position, array $labels, array $sno, array $values, $min, $max)
    {
        return [
            'default_name' => $name,
            'value' => $value,
            'asperui_value' => $display,
            'Field_description' => 'Data',
            'type' => 'Range Value',
            'data_type' => 'UnsignedInt',
            'no_of_bytes' => 1,
            'byte_start_position' => $position,
            'ui_type' => $uiType,
            'local_control' => 'enable',
            'asperui' => $labels,
            'sno_asperui' => $sno,
            'asperui_values' => $values,
            'ui_description' => 'Read/Write',
            'slider_step_value' => $uiType === 'Slider' ? 1 : 0,
            'display_value' => ['min' => $min, 'max' => $max],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $commands
     * @param array<int, array<string, mixed>> $response
     * @param array{0:string,1:string,2:string} $trigger
     * @return array<string, mixed>
     */
    private static function wrapFrame($name, array $commands, array $response, array $trigger)
    {
        $multiple = !empty($response) ? ['false', 'true', 'false'] : ['false', 'false', 'false'];

        return [
            'name' => $name,
            'multiple_ui' => $multiple,
            'multiple_ui_by_source' => [
                'command' => $multiple[0],
                'response' => $multiple[1],
                'error' => $multiple[2],
            ],
            'trigger_ui' => $trigger,
            'commands' => $commands,
            'response' => $response,
            'error' => [],
        ];
    }
}
