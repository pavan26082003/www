<?php

namespace App\Services;

/**
 * Splits a stored device UI schema for the app.
 *
 * page_no=N  -> that page's controls and frames, plus a light index of every page.
 * part=meta  -> theme, page index, and links. No controls and no frame trees.
 * Neither    -> caller keeps the full document (this class is not asked to slice).
 *
 * The app loads later pages from paging.nextPageApi / paging.pages[].pageApi.
 */
class DeviceUiSchemaPageSlicer
{
    /**
     * @param string $part
     * @param string $pageNo
     * @return string full|meta|page|revision
     */
    public static function resolveMode($part, $pageNo)
    {
        $part = strtolower(trim((string) $part));
        $pageNo = trim((string) $pageNo);
        if (in_array($part, ['revision', 'version', 'layout_version'], true)) {
            return 'revision';
        }
        if ($part === 'meta' || $part === 'shell') {
            return 'meta';
        }
        if ($pageNo !== '' || $part === 'page') {
            return 'page';
        }

        return 'full';
    }

    /**
     * @param array $schema
     * @param string $part
     * @param string $pageNo
     * @param array $context model_no, node_id, base_url, updated_at
     * @return array
     */
    public static function apply(array $schema, $part, $pageNo, array $context = [])
    {
        $mode = self::resolveMode($part, $pageNo);
        if ($mode === 'full' || $mode === 'revision') {
            return [
                'ok' => true,
                'mode' => $mode,
                'schema' => $schema,
                'paging' => null,
                'message' => 'Schema found',
            ];
        }

        $pages = self::indexPages($schema);
        if ($pages === []) {
            return [
                'ok' => true,
                'mode' => 'full',
                'schema' => $schema,
                'paging' => null,
                'message' => 'Schema found',
            ];
        }

        $paging = self::paging($pages, $context, $mode === 'page' ? $pageNo : '');

        if ($mode === 'meta') {
            return [
                'ok' => true,
                'mode' => 'meta',
                'schema' => self::metaDocument($schema, $pages),
                'paging' => $paging,
                'message' => 'Schema meta',
            ];
        }

        $match = self::findPage($pages, $pageNo);
        if ($match === null) {
            return [
                'ok' => false,
                'mode' => 'page',
                'error' => 'PAGE_NOT_FOUND',
                'message' => 'Page not found in schema',
                'paging' => $paging,
            ];
        }

        $paging['pageNo'] = $match['pageNo'];
        $paging['pageIndex'] = $match['index'];
        $paging['pageApi'] = self::pageUrl($context, $match['pageNo']);
        $next = isset($pages[$match['index'] + 1]) ? $pages[$match['index'] + 1] : null;
        $prev = $match['index'] > 0 && isset($pages[$match['index'] - 1]) ? $pages[$match['index'] - 1] : null;
        $paging['nextPageApi'] = $next ? self::pageUrl($context, $next['pageNo']) : null;
        $paging['prevPageApi'] = $prev ? self::pageUrl($context, $prev['pageNo']) : null;

        return [
            'ok' => true,
            'mode' => 'page',
            'schema' => self::pageDocument($schema, $pages, $match),
            'paging' => $paging,
            'message' => 'Schema page ' . $match['pageNo'],
        ];
    }

    /**
     * @param array $schema
     * @return array<int, array<string, mixed>>
     */
    private static function indexPages(array $schema)
    {
        $raw = isset($schema['pages']) && is_array($schema['pages']) ? $schema['pages'] : [];
        $pages = [];
        $seen = [];
        foreach ($raw as $index => $page) {
            if (!is_array($page)) {
                continue;
            }
            $pageNo = trim((string) ($page['pageNo'] ?? $page['page_no'] ?? ''));
            if ($pageNo === '' && isset($page['id'])) {
                $id = trim((string) $page['id']);
                if (preg_match('/(\d+)$/', $id, $hit)) {
                    $pageNo = (string) ((int) $hit[1]);
                }
            }
            if ($pageNo === '') {
                $pageNo = (string) (count($pages) + 1);
            }
            $key = self::numberKey($pageNo);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $title = trim((string) ($page['title'] ?? $page['pageName'] ?? $page['name'] ?? ''));
            if ($title === '') {
                $title = 'Page ' . $pageNo;
            }
            $pages[] = [
                'pageNo' => $pageNo,
                'id' => trim((string) ($page['id'] ?? ('page_' . $pageNo))),
                'title' => $title,
                'index' => count($pages),
                'controlCount' => isset($page['controlIds']) && is_array($page['controlIds'])
                    ? count($page['controlIds'])
                    : (int) ($page['controlCount'] ?? 0),
                'source' => $page,
            ];
        }

        if ($pages === [] && isset($schema['controls']) && is_array($schema['controls'])) {
            foreach ($schema['controls'] as $control) {
                if (!is_array($control)) {
                    continue;
                }
                $pageNo = trim((string) ($control['pageNo'] ?? $control['page_no'] ?? ''));
                if ($pageNo === '') {
                    continue;
                }
                $key = self::numberKey($pageNo);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $title = trim((string) ($control['pageName'] ?? ''));
                $pages[] = [
                    'pageNo' => $pageNo,
                    'id' => trim((string) ($control['pageId'] ?? ('page_' . $pageNo))),
                    'title' => $title !== '' ? $title : ('Page ' . $pageNo),
                    'index' => count($pages),
                    'controlCount' => 0,
                    'source' => [
                        'id' => 'page_' . $pageNo,
                        'pageNo' => $pageNo,
                        'title' => $title !== '' ? $title : ('Page ' . $pageNo),
                    ],
                ];
            }
        }

        return $pages;
    }

    /**
     * @param array $pages
     * @param string $pageNo
     * @return array|null
     */
    private static function findPage(array $pages, $pageNo)
    {
        $pageNo = trim((string) $pageNo);
        if ($pageNo === '' && isset($pages[0])) {
            return $pages[0];
        }
        foreach ($pages as $page) {
            if (self::samePageNo($page['pageNo'], $pageNo) || strcasecmp((string) $page['id'], $pageNo) === 0) {
                return $page;
            }
            if (strcasecmp((string) $page['title'], $pageNo) === 0) {
                return $page;
            }
        }

        return null;
    }

    /**
     * @param array $pages
     * @param array $context
     * @param string $activePageNo
     * @return array
     */
    private static function paging(array $pages, array $context, $activePageNo)
    {
        $updatedAt = trim((string) ($context['updated_at'] ?? ''));
        $revision = function_exists('efactor_schema_revision')
            ? (int) efactor_schema_revision($updatedAt)
            : ($updatedAt !== '' ? (int) strtotime($updatedAt) : 0);

        $list = [];
        foreach ($pages as $page) {
            $list[] = [
                'pageNo' => $page['pageNo'],
                'id' => $page['id'],
                'title' => $page['title'],
                'index' => $page['index'],
                'controlCount' => $page['controlCount'],
                'pageApi' => self::pageUrl($context, $page['pageNo']),
            ];
        }

        $active = trim((string) $activePageNo) !== '' ? self::findPage($pages, $activePageNo) : null;

        return [
            'pageCount' => count($pages),
            'pageNo' => $active ? $active['pageNo'] : null,
            'pageIndex' => $active ? $active['index'] : null,
            'revision' => $revision,
            'pages' => $list,
            'pageApi' => $active ? self::pageUrl($context, $active['pageNo']) : null,
            'nextPageApi' => null,
            'prevPageApi' => null,
            'metaApi' => self::metaUrl($context),
        ];
    }

    /**
     * @param array $schema
     * @param array $pages
     * @return array
     */
    private static function metaDocument(array $schema, array $pages)
    {
        $schema['controls'] = [];
        $schema['pages'] = self::lightPages($pages, false);
        $schema['actions'] = new \stdClass();
        if (isset($schema['settings']) && is_array($schema['settings'])) {
            $schema['settings']['controlOrder'] = [];
        }
        $schema = self::stripFrameTrees($schema);
        $schema = self::stripStudioPreview($schema);
        if (isset($schema['ui']['widgetTree']) && is_array($schema['ui']['widgetTree'])) {
            $schema['ui']['widgetTree']['children'] = [];
        }
        if (isset($schema['state']) && is_array($schema['state'])) {
            $schema['state']['activePageIndex'] = 0;
            if (isset($schema['state']['device']) && is_array($schema['state']['device'])) {
                $schema['state']['device']['parameters'] = new \stdClass();
                unset($schema['state']['device']['config']);
            }
        }
        if (isset($schema['deviceState']) && is_array($schema['deviceState'])) {
            $schema['deviceState']['parameters'] = new \stdClass();
            unset($schema['deviceState']['config']);
        }
        if (!isset($schema['meta']) || !is_array($schema['meta'])) {
            $schema['meta'] = [];
        }
        $schema['meta']['pageCount'] = count($pages);
        $schema['meta']['delivery'] = 'meta';

        return $schema;
    }

    /**
     * @param array $schema
     * @param array $pages
     * @param array $match
     * @return array
     */
    private static function pageDocument(array $schema, array $pages, array $match)
    {
        $kept = [];
        $order = [];
        if (isset($schema['controls']) && is_array($schema['controls'])) {
            foreach ($schema['controls'] as $control) {
                if (!is_array($control) || !self::controlOnPage($control, $match)) {
                    continue;
                }
                $kept[] = $control;
                if (isset($control['id'])) {
                    $order[] = $control['id'];
                }
            }
        }
        $schema['controls'] = $kept;
        $schema['pages'] = self::lightPages($pages, true);
        if (isset($schema['navigation']) && is_array($schema['navigation'])) {
            $schema['navigation']['initial'] = $match['id'];
            $schema['navigation']['pages'] = array_map(static function ($page) {
                return $page['id'];
            }, $pages);
        }
        if (isset($schema['settings']) && is_array($schema['settings'])) {
            $schema['settings']['controlOrder'] = $order;
        }
        if (isset($schema['state']) && is_array($schema['state'])) {
            $schema['state']['activePageIndex'] = $match['index'];
            $schema['state']['activePageId'] = $match['id'];
            $schema['state']['activePageNo'] = $match['pageNo'];
            $schema['state']['activePageName'] = $match['title'];
        }
        if (isset($schema['ui']['widgetTree']['children']) && is_array($schema['ui']['widgetTree']['children'])) {
            $schema['ui']['widgetTree']['children'] = array_values(array_filter(
                $schema['ui']['widgetTree']['children'],
                static function ($node) use ($match) {
                    if (!is_array($node)) {
                        return false;
                    }
                    $props = isset($node['properties']) && is_array($node['properties']) ? $node['properties'] : [];
                    $pageNo = trim((string) ($props['pageNo'] ?? $props['page_no'] ?? ''));
                    if ($pageNo === '') {
                        return true;
                    }

                    return DeviceUiSchemaPageSlicer::samePageNo($pageNo, $match['pageNo']);
                }
            ));
        }
        $schema = self::limitConfigToPage($schema, $match);
        $schema = self::stripStudioPreview($schema);
        if (!isset($schema['meta']) || !is_array($schema['meta'])) {
            $schema['meta'] = [];
        }
        $schema['meta']['pageCount'] = count($pages);
        $schema['meta']['deliveredPageNo'] = $match['pageNo'];
        $schema['meta']['delivery'] = 'page';
        $schema['meta']['totalControlCount'] = count($kept);

        return $schema;
    }

    /**
     * @param array $control
     * @param array $page
     * @return bool
     */
    private static function controlOnPage(array $control, array $page)
    {
        $pageNo = trim((string) ($control['pageNo'] ?? $control['page_no'] ?? ''));
        if ($pageNo !== '' && self::samePageNo($pageNo, $page['pageNo'])) {
            return true;
        }
        $pageId = trim((string) ($control['pageId'] ?? ''));
        if ($pageId !== '' && strcasecmp($pageId, (string) $page['id']) === 0) {
            return true;
        }
        $pageName = trim((string) ($control['pageName'] ?? ''));
        if ($pageName !== '' && strcasecmp($pageName, (string) $page['title']) === 0) {
            return true;
        }

        return $pageNo === '' && $pageId === '' && $pageName === '' && (int) $page['index'] === 0;
    }

    /**
     * @param array $pages
     * @param bool $keepControlIds
     * @return array
     */
    private static function lightPages(array $pages, $keepControlIds)
    {
        $light = [];
        foreach ($pages as $page) {
            $source = isset($page['source']) && is_array($page['source']) ? $page['source'] : [];
            $row = [
                'id' => $page['id'],
                'pageNo' => $page['pageNo'],
                'title' => $page['title'],
                'index' => $page['index'],
                'controlCount' => $page['controlCount'],
            ];
            if ($keepControlIds && isset($source['controlIds']) && is_array($source['controlIds'])) {
                $row['controlIds'] = $source['controlIds'];
                $row['controlCount'] = count($source['controlIds']);
            }
            $light[] = $row;
        }

        return $light;
    }

    /**
     * Drop every copy of the hardware frame tree. Meta does not render controls.
     *
     * @param array $schema
     * @return array
     */
    private static function stripFrameTrees(array $schema)
    {
        $strip = static function ($config) {
            if (!is_array($config)) {
                return $config;
            }
            if (isset($config['devices']) && is_array($config['devices'])) {
                foreach ($config['devices'] as $index => $device) {
                    if (!is_array($device)) {
                        continue;
                    }
                    $device['pages'] = new \stdClass();
                    $config['devices'][$index] = $device;
                }
            }

            return $config;
        };

        if (isset($schema['deviceConfig'])) {
            $schema['deviceConfig'] = $strip($schema['deviceConfig']);
        }
        if (isset($schema['node_details'][0]['config'])) {
            $schema['node_details'][0]['config'] = $strip($schema['node_details'][0]['config']);
        }
        unset($schema['v2_node_details']);

        return $schema;
    }

    /**
     * Keep frames for the opened page only. If the page name cannot be matched,
     * leave the config alone so a command frame is not deleted by a bad guess.
     *
     * @param array $schema
     * @param array $page
     * @return array
     */
    private static function limitConfigToPage(array $schema, array $page)
    {
        $limit = static function ($config) use ($page) {
            if (!is_array($config) || !isset($config['devices']) || !is_array($config['devices'])) {
                return $config;
            }
            foreach ($config['devices'] as $index => $device) {
                if (!is_array($device) || !isset($device['pages']) || !is_array($device['pages'])) {
                    continue;
                }
                $kept = [];
                foreach ($device['pages'] as $name => $frames) {
                    if (self::framePageMatches($name, $page)) {
                        $kept[$name] = $frames;
                    }
                }
                if ($kept !== []) {
                    $device['pages'] = $kept;
                    $config['devices'][$index] = $device;
                }
            }

            return $config;
        };

        if (isset($schema['deviceConfig'])) {
            $schema['deviceConfig'] = $limit($schema['deviceConfig']);
        }
        if (isset($schema['node_details'][0]['config'])) {
            $schema['node_details'][0]['config'] = $limit($schema['node_details'][0]['config']);
        }
        if (isset($schema['deviceState']['config'])) {
            $schema['deviceState']['config'] = $limit($schema['deviceState']['config']);
        }
        if (isset($schema['state']['device']['config'])) {
            $schema['state']['device']['config'] = $limit($schema['state']['device']['config']);
        }

        return $schema;
    }

    /**
     * @param string $name
     * @param array $page
     * @return bool
     */
    private static function framePageMatches($name, array $page)
    {
        $name = trim((string) $name);
        if ($name === '') {
            return false;
        }
        if (strcasecmp($name, (string) $page['title']) === 0) {
            return true;
        }
        if (self::samePageNo($name, $page['pageNo'])) {
            return true;
        }
        if (strcasecmp($name, 'Page ' . $page['pageNo']) === 0) {
            return true;
        }
        if (preg_match('/^page\s*0*(\d+)$/i', $name, $hit)) {
            return self::samePageNo($hit[1], $page['pageNo']);
        }

        return false;
    }

    /**
     * @param array $schema
     * @return array
     */
    private static function stripStudioPreview(array $schema)
    {
        if (isset($schema['extensions']) && is_array($schema['extensions'])) {
            unset($schema['extensions']['exactHtmlPreview']);
        }

        return $schema;
    }

    /**
     * @param array $context
     * @param string $pageNo
     * @return string
     */
    private static function pageUrl(array $context, $pageNo)
    {
        return self::baseQuery($context) . '&page_no=' . rawurlencode((string) $pageNo);
    }

    /**
     * @param array $context
     * @return string
     */
    private static function metaUrl(array $context)
    {
        return self::baseQuery($context) . '&part=meta';
    }

    /**
     * @param array $context
     * @return string
     */
    private static function baseQuery(array $context)
    {
        $base = trim((string) ($context['base_url'] ?? ''));
        if ($base === '') {
            $base = '/v8/api_schema.php';
        }
        $url = $base . '?model_no=' . rawurlencode((string) ($context['model_no'] ?? ''));
        $nodeId = trim((string) ($context['node_id'] ?? ''));
        if ($nodeId !== '') {
            $url .= '&node_id=' . rawurlencode($nodeId);
        }

        return $url;
    }

    /**
     * @param string $left
     * @param string $right
     * @return bool
     */
    public static function samePageNo($left, $right)
    {
        $left = trim((string) $left);
        $right = trim((string) $right);
        if ($left !== '' && strcasecmp($left, $right) === 0) {
            return true;
        }
        if ($left !== '' && $right !== '' && ctype_digit($left) && ctype_digit($right)) {
            return (int) $left === (int) $right;
        }

        return false;
    }

    /**
     * @param string $pageNo
     * @return string
     */
    private static function numberKey($pageNo)
    {
        $pageNo = trim((string) $pageNo);
        if ($pageNo !== '' && ctype_digit($pageNo)) {
            return (string) (int) $pageNo;
        }

        return strtolower($pageNo);
    }
}
