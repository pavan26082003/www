<?php
/**
 * Catalogue lookup for auto_get_nodes_params.
 *
 * Some firmware rows are stored under a module name (smartplug_8266_EF)
 * that has no product_api definition. The parameter map for that hardware
 * lives on EF_smart_plug. This file only remaps the catalogue read.
 * It does not change which device table the row is loaded from.
 */

if (!function_exists('ef_firmware_catalog_aliases')) {
    function ef_firmware_catalog_aliases()
    {
        return array(
            'smartplug_8266_ef' => 'EF_smart_plug',
            'smart_plug_8266' => 'EF_smart_plug',
            '8266_smartplug_ef' => 'EF_smart_plug',
        );
    }
}

if (!function_exists('ef_resolve_catalog_model')) {
    /**
     * Use the firmware name when product_api already defines it.
     * Otherwise use the known catalogue model.
     */
    function ef_resolve_catalog_model($db, $modelName)
    {
        $modelName = trim((string) $modelName);
        if ($modelName === '') {
            return $modelName;
        }

        $aliases = ef_firmware_catalog_aliases();
        $key = strtolower($modelName);
        if (!isset($aliases[$key])) {
            return $modelName;
        }

        if (is_object($db) && method_exists($db, 'num_rows')) {
            $escaped = method_exists($db, 'escape') ? $db->escape($modelName) : addslashes($modelName);
            $count = $db->num_rows("SELECT parameter_name FROM product_api WHERE model_name='" . $escaped . "' LIMIT 1");
            if (is_numeric($count) && (int) $count > 0) {
                return $modelName;
            }
        }

        return $aliases[$key];
    }
}

if (!function_exists('ef_normalize_toggle_columns')) {
    /**
     * product_api toggle maps match the hex bytes 00 and 01.
     * Rows sometimes store 0, 1, true, or false.
     */
    function ef_normalize_toggle_columns($row)
    {
        if (!is_array($row)) {
            return $row;
        }

        foreach (array('power', 'Child Lock') as $column) {
            if (!array_key_exists($column, $row)) {
                continue;
            }
            $value = strtolower(trim((string) $row[$column]));
            if ($value === '1' || $value === 'true' || $value === 'on') {
                $row[$column] = '01';
            } elseif ($value === '0' || $value === 'false' || $value === 'off') {
                $row[$column] = '00';
            }
        }

        return $row;
    }
}

if (!function_exists('ef_decode_ef_smart_plug_frame')) {
    /**
     * EF_smart_plug Get Status frame, 32 bytes, header DEE7.
     * Voltage is the unsigned 2-byte field (0x00F0 = 240 V).
     *
     * @return array<string, mixed>
     */
    function ef_decode_ef_smart_plug_frame($payload)
    {
        $hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string) $payload));
        if (strlen($hex) < 64 || substr($hex, 0, 4) !== 'DEE7') {
            return array();
        }

        $chunk = function ($byteOffset, $bytes) use ($hex) {
            return substr($hex, $byteOffset * 2, $bytes * 2);
        };
        $uint = function ($byteOffset, $bytes) use ($chunk) {
            $piece = $chunk($byteOffset, $bytes);
            if ($piece === '') {
                return null;
            }
            return hexdec($piece);
        };
        $asFloat = function ($byteOffset) use ($chunk) {
            $piece = $chunk($byteOffset, 4);
            if ($piece === '') {
                return null;
            }
            if (function_exists('hexToFloat')) {
                return (float) sprintf('%.2f', hexToFloat($piece));
            }
            return hexdec($piece);
        };
        $asToggle = function ($byteOffset) use ($chunk) {
            $piece = $chunk($byteOffset, 1);
            if ($piece === '01') {
                return 'true';
            }
            if ($piece === '00') {
                return 'false';
            }
            return null;
        };

        $errorLabels = array(
            '00' => 'No error',
            '01' => 'Over Load',
            '02' => 'High Voltage',
            '03' => 'Low Voltage',
            '04' => 'Child Lock',
            '05' => 'No Configaration Done',
        );
        $errorByte = $chunk(30, 1);

        return array(
            'power' => $asToggle(2),
            'Child Lock' => $asToggle(3),
            'Model Num' => $uint(4, 1),
            'avg powerper 1 Hr (Wh)' => $uint(6, 4),
            'power factor (%)' => $uint(10, 1),
            'Total Watt (W)' => $uint(11, 2),
            'Current (A)' => $asFloat(13),
            'Voltage (V)' => $uint(17, 2),
            'units (Kw)' => $asFloat(19),
            'Timer (Min)' => $uint(23, 1),
            'Remaining Time (Min)' => $uint(24, 1),
            'High voltage cutoff (V)' => $uint(25, 2),
            'Low voltage cutoff (V)' => $uint(27, 2),
            'Over load cutoff (A)' => $uint(29, 1),
            'Error' => isset($errorLabels[$errorByte]) ? $errorLabels[$errorByte] : $errorByte,
        );
    }
}

if (!function_exists('ef_overlay_catalog_frame')) {
    /**
     * Fill an empty or raw page from the live status frame.
     * Toggle values already produced by product_api are left in place.
     * Measurement fields always follow the frame, because those bytes change while the plug is online.
     */
    function ef_overlay_catalog_frame(array $device, $deviceKey, $pageName, $payload)
    {
        $readings = ef_decode_ef_smart_plug_frame($payload);
        if ($readings === array()) {
            return $device;
        }

        if (!isset($device[$deviceKey]) || !is_array($device[$deviceKey])) {
            $device[$deviceKey] = array();
        }
        if (!isset($device[$deviceKey][$pageName]) || !is_array($device[$deviceKey][$pageName])) {
            $device[$deviceKey][$pageName] = array();
        }

        $keepExisting = array('power' => true, 'Child Lock' => true, 'name' => true);
        foreach ($readings as $name => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $current = $device[$deviceKey][$pageName][$name] ?? null;
            $missing = $current === null || $current === '' || $current === 'null';
            if (isset($keepExisting[$name]) && !$missing) {
                continue;
            }
            $device[$deviceKey][$pageName][$name] = $value;
        }

        return $device;
    }
}
