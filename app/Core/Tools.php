<?php

declare(strict_types=1);

namespace Mcp\Core;

use Atro\Core\Utils\Metadata;

/**
 * The MCP tools. Each call checks the connection's scopes, then calls the AtroPIM API as the user.
 * Definitions (descriptions and input schemas) live in Resources/mcp/tools.json.
 */
class Tools
{
    private const TEXT_TYPES = ['varchar', 'text', 'wysiwyg', 'email', 'url', 'markdown'];
    private const HIDDEN_TYPES = ['jsonObject', 'jsonArray'];
    /** Record actions that need an interactive UI (dialogs, previews). */
    private const UI_ACTIONS = ['email', 'previewTemplate', 'suggestValue'];

    private static ?array $definitions = null;

    public function __construct(
        private readonly Api $api,
        private readonly Scopes $scopes,
        private readonly Metadata $metadata,
        private readonly string $publicUrl,
        private readonly ?\Closure $canRead = null,
    ) {
    }

    public static function definitions(): array
    {
        return self::$definitions ??= json_decode(
            file_get_contents(dirname(__DIR__) . '/Resources/mcp/tools.json'), true, 512, JSON_THROW_ON_ERROR
        );
    }

    /**
     * Input schemas decoded as objects, for the wire: with arrays, an empty JSON object such as
     * "properties": {} would be sent as [] and strict clients reject the tool.
     */
    private static function wireSchemas(): array
    {
        static $schemas = null;
        if ($schemas === null) {
            $schemas = [];
            foreach (json_decode(file_get_contents(dirname(__DIR__) . '/Resources/mcp/tools.json'), false, 512, JSON_THROW_ON_ERROR) as $t) {
                $schemas[$t->name] = $t->inputSchema;
            }
        }

        return $schemas;
    }

    /** Tools the scopes offer, as MCP tool objects. */
    public function listed(): array
    {
        $out = [];
        $schemas = self::wireSchemas();
        foreach (self::definitions() as $t) {
            if ($this->scopes->offers($t['op'])) {
                $out[] = [
                    'name'        => $t['name'],
                    'title'       => $t['title'],
                    'description' => $t['description'],
                    'inputSchema' => $schemas[$t['name']],
                    'annotations' => (object)(['title' => $t['title']] + $t['annotations']),
                ];
            }
        }

        return $out;
    }

    public static function definition(string $name): ?array
    {
        foreach (self::definitions() as $t) {
            if ($t['name'] === $name) {
                return $t;
            }
        }

        return null;
    }

    public function call(string $name, array $args): mixed
    {
        $def = self::definition($name);
        if ($def === null || !$this->scopes->offers($def['op'])) {
            throw new McpError(McpError::TOOL_NOT_ALLOWED, "Unknown tool $name");
        }
        $args = Schema::apply($def['inputSchema'], $args);
        $method = lcfirst(str_replace('_', '', ucwords($name, '_')));

        return $this->$method(...$args);
    }

    // ---- access ---------------------------------------------------------------------

    /** @return array{0: array{name:string,cls:string,attributes:bool}, 1: array} */
    private function resolve(string $name): array
    {
        $scope = $this->metadata->get(['scopes', $name]);
        $defs = $this->metadata->get(['entityDefs', $name]);
        if (empty($scope['entity']) || empty($defs) || !empty($scope['disabled'])) {
            throw new McpError(McpError::NOT_FOUND, "Unknown entity \"$name\"");
        }

        return [['name' => $name, 'cls' => Scopes::classify($name, $scope), 'attributes' => ($scope['hasAttribute'] ?? null) === true], $defs];
    }

    private static function fieldType(array $defs, string $key): ?string
    {
        $fields = $defs['fields'] ?? [];
        $f = $fields[$key] ?? null;
        if ($f === null) {
            foreach (['Ids', 'Id', 'Names', 'Name'] as $suffix) {
                if (str_ends_with($key, $suffix) && isset($fields[substr($key, 0, -strlen($suffix))])) {
                    $f = $fields[substr($key, 0, -strlen($suffix))];
                    break;
                }
            }
        }

        return $f ? (string)($f['type'] ?? '') : null;
    }

    /** Resolve an entity and check the scopes allow $op on it. Returns its entityDefs. */
    private function guard(string $op, string $name, ?array $data = null, ?string $target = null): array
    {
        [$info, $defs] = $this->resolve($name);
        $targetInfo = $target !== null ? $this->resolve($target)[0] : null;
        $types = $data ? array_map(fn ($k) => self::fieldType($defs, (string)$k), array_keys($data)) : [];
        foreach ([$info, $targetInfo] as $e) {
            if (Scopes::isSecret($e)) {
                throw new McpError(McpError::TOOL_NOT_ALLOWED, "{$e['name']} holds sessions or credentials and is not available here.");
            }
        }
        if (!$this->scopes->allows($op, $info, $targetInfo, $types)) {
            $allowing = $this->scopes->scopesAllowing($op, $info, $targetInfo, $types);
            $what = $target !== null ? "$op $name -> $target" : "$op on $name";
            $hint = $allowing ? ' Scopes that allow it: ' . implode(', ', $allowing) . '. Reconnect the app with one of them.' : '';
            throw new McpError(McpError::TOOL_NOT_ALLOWED, "$what is not enabled for this connection.$hint");
        }

        return $defs;
    }

    private function relationTarget(string $name, string $rel): string
    {
        $target = $this->resolve($name)[1]['links'][$rel]['entity'] ?? null;
        if (!is_string($target)) {
            throw new McpError(McpError::NOT_FOUND, "$name has no relation \"$rel\"");
        }

        return $target;
    }

    // ---- formatting -------------------------------------------------------------------

    private static function textFields(array $defs): array
    {
        $fields = $defs['fields'] ?? [];
        $wanted = $defs['collection']['textFilterFields'] ?? ['name'];
        $usable = array_values(array_filter($wanted, fn ($f) => in_array((string)($fields[$f]['type'] ?? ''), self::TEXT_TYPES, true)));

        return $usable ?: (isset($fields['name']) ? ['name'] : []);
    }

    private static function defaultSelect(array $defs): array
    {
        $fields = $defs['fields'] ?? [];
        $keys = array_unique(['id', 'name', ...self::textFields($defs), 'modifiedAt']);

        return array_values(array_filter($keys, fn ($f) => $f === 'id' || isset($fields[$f])));
    }

    private static function selection(?array $select, array $defs): array
    {
        return $select ? array_values(array_unique(['id', ...$select])) : self::defaultSelect($defs);
    }

    private static function pick(array $rec, array $keys): array
    {
        return array_intersect_key($rec, array_flip($keys));
    }

    /** Drop internal JSON blobs unless asked for; they duplicate typed fields. */
    private static function visibleFields(array $defs, array $rec): array
    {
        $fields = $defs['fields'] ?? [];

        return array_filter($rec, fn ($k) => !in_array((string)($fields[$k]['type'] ?? ''), self::HIDDEN_TYPES, true), ARRAY_FILTER_USE_KEY);
    }

    private function recordLink(string $entity, string $id): string
    {
        return $this->publicUrl . '/#' . $entity . '/view/' . rawurlencode($id);
    }

    private function withLink(string $entity, array $rec): array
    {
        $out = Format::compact($rec) ?? [];
        if (isset($rec['id']) && is_string($rec['id'])) {
            $out['deepLink'] = $this->recordLink($entity, $rec['id']);
        }

        return $out;
    }

    private static function lang(?string $language, array $extra = []): array
    {
        return ($language ? ['language' => $language] : []) + $extra;
    }

    private static function path(string $entity, ?string $id = null, string $suffix = ''): string
    {
        return '/' . $entity . ($id !== null ? '/' . rawurlencode($id) : '') . $suffix;
    }

    private function recordActions(string $entity, string $id): array
    {
        $actions = $this->api->get('/dynamicActions', ['entityName' => $entity, 'id' => $id, 'type' => 'record']) ?? [];

        return array_values(array_filter($actions, fn ($a) => ($a['action'] ?? null) === 'dynamicAction'
            && !empty($a['data']['action_id'])
            && !in_array((string)($a['type'] ?? ''), self::UI_ACTIONS, true)));
    }

    // ---- catalog-read -------------------------------------------------------------------

    private function listEntities(): array
    {
        $out = [];
        $scopes = $this->metadata->get(['scopes']) ?? [];
        ksort($scopes);
        foreach ($scopes as $name => $scope) {
            if (empty($scope['entity']) || !empty($scope['disabled']) || ($scope['type'] ?? null) === 'Relation') {
                continue;
            }
            if (empty($scope['object']) && empty($scope['tab'])) {
                continue;
            }
            $info = ['name' => $name, 'cls' => Scopes::classify($name, $scope), 'attributes' => ($scope['hasAttribute'] ?? null) === true];
            if (!$this->scopes->allows('read', $info) || ($this->canRead && !($this->canRead)($name))) {
                continue;
            }
            $out[] = Format::compact(['name' => $name, 'type' => $scope['type'] ?? null, 'kind' => $info['cls'], 'hasAttributes' => $info['attributes'] ?: null]);
        }

        return $out;
    }

    private function describeEntity(string $entity): array
    {
        $defs = $this->guard('read', $entity);
        $links = $defs['links'] ?? [];
        $fields = [];
        foreach ($defs['fields'] ?? [] as $name => $f) {
            $type = (string)($f['type'] ?? '');
            if (str_starts_with((string)$name, '_') || !empty($f['emHidden']) || !empty($f['openApiDisabled']) || in_array($type, self::HIDDEN_TYPES, true)) {
                continue;
            }
            if (!empty($f['notStorable']) && $type !== 'linkMultiple') {
                continue;
            }
            $fields[$name] = Format::compact([
                'type'      => $type,
                'required'  => !empty($f['required']) ?: null,
                'readOnly'  => !empty($f['readOnly']) ?: null,
                'options'   => $f['options'] ?? null,
                'entity'    => $links[$name]['entity'] ?? null,
                'multilang' => !empty($f['isMultilang']) ?: null,
                'measure'   => $f['measureId'] ?? null,
            ]) ?? [];
        }
        $relations = [];
        foreach ($links as $name => $link) {
            if (in_array($link['type'] ?? null, ['hasMany', 'manyMany', 'hasChildren'], true) && !empty($link['entity'])) {
                $relations[$name] = $link['entity'];
            }
        }

        return ['entity' => $entity, 'textSearchFields' => self::textFields($defs), 'fields' => (object)$fields, 'relations' => (object)$relations];
    }

    private function searchRecords(string $entity, ?string $query = null, ?array $where = null, ?array $select = null,
        ?string $sortBy = null, ?bool $asc = null, int $limit = 20, int $offset = 0, ?string $language = null): array
    {
        $defs = $this->guard('read', $entity);
        $conditions = $where ?? [];
        if ($query) {
            $fields = self::textFields($defs);
            if (!$fields) {
                throw new McpError(McpError::INVALID_REQUEST, "$entity has no text-search fields; use where");
            }
            $conditions[] = ['type' => 'or', 'value' => array_map(fn ($f) => ['type' => 'like', 'attribute' => $f, 'value' => "%$query%"], $fields)];
        }
        $keys = self::selection($select, $defs);
        $res = $this->api->get(self::path($entity), [
            'select'  => implode(',', $keys),
            'where'   => $conditions ?: null,
            'offset'  => $offset,
            'maxSize' => $limit,
            'sortBy'  => $sortBy,
            'asc'     => $sortBy ? (bool)$asc : null,
        ], self::lang($language));
        $items = $res['list'] ?? [];

        return Format::page((int)($res['total'] ?? 0), count($items), $offset) + [
            'listLink' => $this->publicUrl . '/#' . $entity,
            'items'    => array_map(fn ($r) => $this->withLink($entity, self::pick($r, $keys)), $items),
        ];
    }

    private function globalSearch(string $query): array
    {
        $res = $this->api->get('/globalSearch', ['q' => $query]);
        $out = [];
        foreach ($res['list'] ?? [] as $r) {
            $name = (string)($r['_scope'] ?? '');
            $info = ['name' => $name, 'cls' => Scopes::classify($name, $this->metadata->get(['scopes', $name]) ?? []), 'attributes' => false];
            if ($this->scopes->allows('read', $info)) {
                unset($r['_scope']);
                $out[] = ['entity' => $name] + $this->withLink($name, $r);
            }
        }

        return $out;
    }

    private function getRecord(string $entity, string $id, ?array $select = null, bool $withAttributes = false, ?string $language = null): array
    {
        $defs = $this->guard('read', $entity);
        $rec = $this->api->get(self::path($entity, $id), [], self::lang($language, $withAttributes ? ['Flatten-Attributes' => 'true'] : []));

        return $this->withLink($entity, $select ? self::pick($rec, ['id', ...$select]) : self::visibleFields($defs, $rec));
    }

    private function listRelatedRecords(string $entity, string $id, string $relation, ?array $where = null, ?array $select = null,
        ?string $sortBy = null, ?bool $asc = null, int $limit = 20, int $offset = 0): array
    {
        $this->guard('read', $entity);
        $target = $this->relationTarget($entity, $relation);
        $defs = $this->guard('read', $target);
        $keys = self::selection($select, $defs);
        $res = $this->api->get('/entityRelation', [
            'entityName' => $entity,
            'id'         => $id,
            'link'       => $relation,
            'where'      => $where,
            'offset'     => $offset,
            'maxSize'    => $limit,
            'sortBy'     => $sortBy,
            'asc'        => $sortBy ? (bool)$asc : null,
        ]);
        $items = $res['list'] ?? [];

        return ['entity' => $target] + Format::page((int)($res['total'] ?? 0), count($items), $offset) + [
            'items' => array_map(fn ($r) => $this->withLink($target, self::pick($r, $keys)), $items),
        ];
    }

    private function getAttributeValues(string $entity, string $id, ?string $language = null): array
    {
        $this->guard('read', $entity);
        $values = $this->api->get(self::path($entity, $id, '/attributeValues'), [], self::lang($language)) ?? [];
        $ids = array_values(array_unique(array_map(fn ($v) => (string)($v['attributeId'] ?? ''), $values)));
        $names = [];
        if ($ids) {
            $attrs = $this->api->get('/Attribute', [
                'select'  => 'id,name,code',
                'where'   => [['type' => 'in', 'attribute' => 'id', 'value' => $ids]],
                'maxSize' => count($ids),
            ]);
            foreach ($attrs['list'] ?? [] as $a) {
                $names[(string)$a['id']] = ['name' => $a['name'] ?? null, 'code' => $a['code'] ?? null];
            }
        }
        $out = [];
        foreach ($values as $v) {
            $flags = [];
            foreach (['required', 'readOnly', 'protected', 'visible'] as $k) {
                $flags[$k] = $v[$k] ?? null;
                unset($v[$k]);
            }
            // Only report flags that deviate from the default.
            $out[] = Format::compact(($names[(string)($v['attributeId'] ?? '')] ?? []) + $v + [
                'required'  => $flags['required'] ?: null,
                'readOnly'  => $flags['readOnly'] ?: null,
                'protected' => $flags['protected'] ?: null,
                'hidden'    => $flags['visible'] === false ? true : null,
            ]);
        }

        return $out;
    }

    // ---- editing ------------------------------------------------------------------------

    private function updateRecord(string $entity, string $id, array $data): array
    {
        $this->guard('update', $entity, $data);
        $rec = $this->api->request('PATCH', self::path($entity, $id), [], (object)$data);
        if ($rec === null) {
            return ['id' => $id, 'notModified' => true, 'deepLink' => $this->recordLink($entity, $id)];
        }

        return $this->withLink($entity, $rec);
    }

    private function setAttributeValues(string $entity, string $id, array $values): array
    {
        foreach ($values as $v) {
            if (!is_array($v) || !is_string($v['attributeId'] ?? null)) {
                throw new McpError(McpError::INVALID_REQUEST, 'Every value needs an attributeId');
            }
        }
        $this->guard('attributes', $entity);
        $this->api->request('POST', self::path($entity, $id, '/upsertAttributeValues'), [], $values);

        return ['updated' => count($values), 'deepLink' => $this->recordLink($entity, $id)];
    }

    private function listRecordActions(string $entity, string $id): array
    {
        $this->guard('action', $entity);

        return array_map(fn ($a) => ['actionId' => $a['data']['action_id'], 'label' => $a['label'] ?? null, 'type' => $a['type'] ?? null],
            $this->recordActions($entity, $id));
    }

    private function runRecordAction(string $entity, string $id, string $actionId): array
    {
        $this->guard('action', $entity);
        // Re-read so only actions valid for the record's current state can run.
        $action = null;
        foreach ($this->recordActions($entity, $id) as $a) {
            if ($a['data']['action_id'] === $actionId) {
                $action = $a;
            }
        }
        if ($action === null) {
            throw new McpError(McpError::NOT_FOUND, "Action $actionId is not available on this record now");
        }
        $suffix = ($action['type'] ?? '') . (!empty($action['inBackground']) ? 'Async' : '');
        $res = $this->api->request('POST', '/Action/' . rawurlencode($actionId) . '/' . $suffix, [], ['entityId' => $id]);
        if (is_array($res) && ($res['success'] ?? null) === false) {
            throw new McpError(McpError::INVALID_REQUEST, (string)($res['message'] ?? 'Action failed'));
        }

        return Format::compact(['action' => $action['label'] ?? null] + (is_array($res) ? $res : []) + ['deepLink' => $this->recordLink($entity, $id)]);
    }

    private function createRecord(string $entity, array $data): array
    {
        $this->guard('create', $entity);

        return $this->withLink($entity, $this->api->request('POST', self::path($entity), [], (object)$data) ?? []);
    }

    private function linkRecords(string $entity, string $id, string $relation, array $ids): array
    {
        $this->guard('link', $entity, null, $this->relationTarget($entity, $relation));
        $this->api->request('POST', '/entityRelation', [], ['entityName' => $entity, 'id' => $id, 'link' => $relation, 'ids' => $ids]);

        return ['linked' => count($ids)];
    }

    private function unlinkRecords(string $entity, string $id, string $relation, array $ids): array
    {
        $this->guard('link', $entity, null, $this->relationTarget($entity, $relation));
        $this->api->request('DELETE', '/entityRelation', ['entityName' => $entity, 'id' => $id, 'link' => $relation, 'ids' => implode(',', $ids)]);

        return ['unlinked' => count($ids)];
    }

    private function uploadFileFromUrl(string $url, string $name, ?string $folderId = null): array
    {
        $this->guard('upload', 'File');
        $body = ['url' => $url, 'name' => $name] + ($folderId ? ['folderId' => $folderId] : []);

        return $this->withLink('File', $this->api->request('POST', '/File', [], $body) ?? []);
    }

    private function shareFile(string $id): mixed
    {
        $this->guard('share', 'File');

        return $this->api->request('POST', self::path('File', $id, '/createSharedUrl'));
    }

    // ---- bulk-data ------------------------------------------------------------------------

    private function upsertRecords(array $items, bool $background = false): mixed
    {
        foreach ($items as $i) {
            if (!is_string($i['entity'] ?? null) || !is_array($i['payload'] ?? null)) {
                throw new McpError(McpError::INVALID_REQUEST, 'Each item needs entity and payload');
            }
        }
        if (!$background && count($items) > 100) {
            throw new McpError(McpError::INVALID_REQUEST, 'Use background for more than 100 items');
        }
        foreach (array_unique(array_column($items, 'entity')) as $name) {
            $this->guard('bulk', $name);
        }
        $body = array_map(fn ($i) => ['entity' => $i['entity'], 'payload' => (object)$i['payload']], $items);
        if ($background) {
            return $this->api->request('POST', '/upsertAsync', [], $body);
        }
        $res = $this->api->request('POST', '/upsert', [], $body) ?? [];
        $out = [];
        foreach ($items as $n => $item) {
            $r = $res[$n] ?? [];
            // Older AtroCore versions nest the record under `entity`; newer ones return `id` directly.
            $recId = $r['id'] ?? (is_array($r['entity'] ?? null) ? ($r['entity']['id'] ?? null) : null);
            $out[] = Format::compact([
                'status'   => $r['status'] ?? null,
                'message'  => $r['message'] ?? null,
                'id'       => $recId,
                'deepLink' => $recId ? $this->recordLink($item['entity'], (string)$recId) : null,
            ]);
        }

        return $out;
    }

    private function massUpdateRecords(string $entity, array $values, ?array $ids = null, ?array $where = null): mixed
    {
        if (($ids === null) === empty($where)) {
            throw new McpError(McpError::INVALID_REQUEST, 'Pass exactly one of ids or where');
        }
        $this->guard('bulk', $entity);
        if ($ids) {
            return $this->api->request('PATCH', '/entityMassUpdate', [], ['entityName' => $entity, 'ids' => $ids, 'values' => (object)$values]);
        }

        return $this->api->request('PATCH', '/entityMassUpdateAsync', [], ['entityName' => $entity, 'where' => $where, 'values' => (object)$values]);
    }

    private function getJob(string $id): mixed
    {
        $this->guard('job', 'Job');
        $job = $this->api->get(self::path('Job', $id));

        return Format::compact(self::pick($job, ['id', 'name', 'status', 'message', 'createdAt', 'startedAt', 'endedAt']));
    }

    // ---- admin ------------------------------------------------------------------------------

    private function deleteRecord(string $entity, string $id): array
    {
        $this->guard('delete', $entity);
        $this->api->request('DELETE', self::path($entity, $id));

        return ['deleted' => true, 'entity' => $entity, 'id' => $id];
    }
}
