<?php

declare(strict_types=1);

namespace Mcp\Core;

/**
 * Tool groups, which are also the OAuth scopes: business-level bundles of operations on classes of entities.
 * AtroPIM's own ACL still applies on top; scopes only narrow what an app may do as the user.
 *
 * Entity classes: catalog (business data), reference (the data model: attributes, units...),
 * system (users, jobs, configuration).
 */
class Scopes
{
    public const ALL = ['catalog-read', 'product-enrichment', 'assets', 'catalog-management', 'bulk-data', 'admin'];

    public const DEFAULT = 'catalog-read';

    public const REFERENCE = [
        'Association', 'Attribute', 'AttributeGroup', 'AttributePanel', 'AttributeRule', 'Classification',
        'ClassificationAttribute', 'Country', 'FileType', 'Language', 'Locale', 'Measure', 'Store', 'Unit',
    ];

    /** Entities without ACL are always system; these have ACL but are still admin-only. */
    public const SYSTEM = [
        'Action', 'ActionExecution', 'ActionExecutionLog', 'ActionHistoryRecord', 'ActionSetLinker', 'Cluster',
        'ClusterItem', 'Consolidation', 'DataPipeline', 'EmailTemplate', 'ExportConfiguratorItem', 'ExportFeed',
        'ExportHttpHeader', 'ExportJob', 'ImportConfiguratorItem', 'ImportFeed', 'ImportHttpHeader', 'ImportJob',
        'ImportJobLog', 'Job', 'LayoutProfile', 'Matching', 'MatchingRule', 'NotificationProfile', 'NotificationRule',
        'NotificationTemplate', 'Prefix', 'PreviewTemplate', 'ScheduledJob', 'Selection', 'SelectionItem', 'Sharing',
        'Storage', 'Team', 'Translation', 'User', 'UserProfile', 'Workflow', 'WorkflowRule', 'WorkflowStage',
        'WorkflowTransition', 'WorkflowTransitionRule', 'McpClient', 'McpConnection',
    ];

    /**
     * Sessions and stored credentials. Refused for every scope, admin included: an agent never needs them,
     * and AtroCore returns some secrets (OAuth tokens of Connection) in plain text fields.
     */
    public const SECRET = ['AuthLogRecord', 'AuthToken', 'Connection', 'McpClient', 'McpConnection'];

    /** [op, entity selector, target selector|null, field type|null] per scope. */
    private const GRANTS = [
        'catalog-read'       => [['read', 'readable', null, null]],
        'product-enrichment' => [
            ['update', 'enrichable', null, null],
            ['attributes', 'enrichable', null, null],
            ['action', 'enrichable', null, null],
        ],
        'assets'             => [
            ['upload', 'File', null, null],
            ['share', 'File', null, null],
            ['update', 'File|Folder', null, null],
            ['create', 'Folder', null, null],
            ['update', 'catalog', null, 'file'],
            ['link', 'catalog', 'File', null],
        ],
        'catalog-management' => [
            ['create', 'catalog', null, null],
            ['update', 'catalog', null, null],
            ['attributes', 'catalog', null, null],
            ['link', 'catalog', 'readable', null],
            ['action', 'catalog', null, null],
        ],
        'bulk-data'          => [['bulk', 'catalog', null, null], ['job', 'Job', null, null]],
        'admin'              => [['*', 'any', null, null]],
    ];

    /** @var string[] */
    public readonly array $scopes;

    /** @param string[] $scopes */
    public function __construct(array $scopes)
    {
        $this->scopes = self::normalize($scopes);
    }

    /**
     * Valid, ordered, deduplicated, with catalog-read always included: an agent has to find a record
     * before changing it.
     *
     * @param string[] $scopes
     * @return string[]
     */
    public static function normalize(array $scopes): array
    {
        $scopes[] = self::DEFAULT;

        return array_values(array_intersect(self::ALL, $scopes));
    }

    /** @return string[] */
    public static function parse(?string $value): array
    {
        return array_values(array_filter(preg_split('/[\s,]+/', (string)$value) ?: []));
    }

    public static function classify(string $name, array $scope): string
    {
        if (($scope['acl'] ?? null) !== true || in_array($name, self::SYSTEM, true)) {
            return 'system';
        }

        return in_array($name, self::REFERENCE, true) ? 'reference' : 'catalog';
    }

    public static function isSecret(?array $entity): bool
    {
        return $entity !== null && in_array($entity['name'], self::SECRET, true);
    }

    /** Whether any of the scopes can perform $op at all; decides which tools are listed. */
    public function offers(string $op): bool
    {
        foreach ($this->grants($this->scopes) as $g) {
            if ($g[0] === $op || $g[0] === '*') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{name:string,cls:string,attributes:bool} $entity
     * @param array{name:string,cls:string,attributes:bool}|null $target
     * @param array<string|null> $fieldTypes field types being written; null for unknown fields
     */
    public function allows(string $op, array $entity, ?array $target = null, array $fieldTypes = []): bool
    {
        return self::check($this->grants($this->scopes), $op, $entity, $target, $fieldTypes);
    }

    /** Scopes that would allow the request; used in error messages. */
    public function scopesAllowing(string $op, array $entity, ?array $target = null, array $fieldTypes = []): array
    {
        return array_values(array_filter(
            self::ALL,
            fn (string $s) => self::check($this->grants([$s]), $op, $entity, $target, $fieldTypes)
        ));
    }

    private function grants(array $scopes): array
    {
        $out = [];
        foreach ($scopes as $s) {
            array_push($out, ...self::GRANTS[$s]);
        }

        return $out;
    }

    private static function check(array $grants, string $op, array $entity, ?array $target, array $fieldTypes): bool
    {
        if (self::isSecret($entity) || self::isSecret($target)) {
            return false;
        }
        $matching = array_filter($grants, fn (array $g) => ($g[0] === $op || $g[0] === '*')
            && self::select($g[1], $entity)
            && ($g[2] === null || ($target !== null && self::select($g[2], $target))));
        foreach ($matching as $g) {
            if ($g[3] === null) {
                return true;
            }
        }
        // Field-restricted grants only cover writes where every field has an allowed type.
        if (empty($matching) || empty($fieldTypes)) {
            return false;
        }
        foreach ($fieldTypes as $type) {
            if (empty(array_filter($matching, fn (array $g) => $g[3] === $type))) {
                return false;
            }
        }

        return true;
    }

    private static function select(string $selector, array $e): bool
    {
        return match ($selector) {
            'any'        => true,
            'catalog'    => $e['cls'] === 'catalog',
            'readable'   => $e['cls'] !== 'system',
            'enrichable' => $e['cls'] === 'catalog' && ($e['name'] === 'Product' || $e['attributes']),
            default      => in_array($e['name'], explode('|', $selector), true),
        };
    }
}
