/**
 * Tool groups: business-level bundles of permissions an operator enables per deployment.
 * Each group grants operations on classes of entities. AtroPIM's own ACL still applies on top.
 */

export const GROUPS = ['catalog-read', 'product-enrichment', 'assets', 'catalog-management', 'bulk-data', 'admin'] as const;
export type Group = (typeof GROUPS)[number];

export type Op = 'read' | 'create' | 'update' | 'attributes' | 'link' | 'action' | 'upload' | 'share' | 'bulk' | 'job' | 'delete';

/** catalog: business data. reference: the data model (attributes, units...). system: users, jobs, config. */
export type EntityClass = 'catalog' | 'reference' | 'system';

export interface EntityInfo {
  name: string;
  cls: EntityClass;
  hasAttributes: boolean;
}

type Selector = (e: EntityInfo) => boolean;

interface Grant {
  op: Op | '*';
  entity: Selector;
  /** For link: the related entity must match. */
  target?: Selector;
  /** For update: only fields of this type. */
  fieldType?: string;
}

const REFERENCE = new Set([
  'Association', 'Attribute', 'AttributeGroup', 'AttributePanel', 'AttributeRule', 'Classification',
  'ClassificationAttribute', 'Country', 'FileType', 'Language', 'Locale', 'Measure', 'Store', 'Unit',
]);

// Entities without ACL (auth tokens, roles, layouts, ...) are always system; these have ACL but are still admin-only.
const SYSTEM = new Set([
  'Action', 'ActionExecution', 'ActionExecutionLog', 'ActionHistoryRecord', 'ActionSetLinker', 'Cluster', 'ClusterItem',
  'Consolidation', 'DataPipeline', 'EmailTemplate', 'ExportConfiguratorItem', 'ExportFeed', 'ExportHttpHeader',
  'ExportJob', 'ImportConfiguratorItem', 'ImportFeed', 'ImportHttpHeader', 'ImportJob', 'ImportJobLog', 'Job',
  'LayoutProfile', 'Matching', 'MatchingRule', 'NotificationProfile', 'NotificationRule', 'NotificationTemplate',
  'Prefix', 'PreviewTemplate', 'ScheduledJob', 'Selection', 'SelectionItem', 'Sharing', 'Storage', 'Team',
  'Translation', 'User', 'UserProfile', 'Workflow', 'WorkflowRule', 'WorkflowStage', 'WorkflowTransition',
  'WorkflowTransitionRule',
]);

export function classify(name: string, scope: Record<string, unknown>): EntityClass {
  if (scope.acl !== true || SYSTEM.has(name)) return 'system';
  return REFERENCE.has(name) ? 'reference' : 'catalog';
}

const any: Selector = () => true;
const catalog: Selector = (e) => e.cls === 'catalog';
const readable: Selector = (e) => e.cls !== 'system';
const enrichable: Selector = (e) => catalog(e) && (e.name === 'Product' || e.hasAttributes);
const named = (...names: string[]): Selector => (e) => names.includes(e.name);

const GRANTS: Record<Group, Grant[]> = {
  'catalog-read': [{ op: 'read', entity: readable }],
  'product-enrichment': [
    { op: 'update', entity: enrichable },
    { op: 'attributes', entity: enrichable },
    { op: 'action', entity: enrichable },
  ],
  assets: [
    { op: 'upload', entity: named('File') },
    { op: 'share', entity: named('File') },
    { op: 'update', entity: named('File', 'Folder') },
    { op: 'create', entity: named('Folder') },
    { op: 'update', entity: catalog, fieldType: 'file' },
    { op: 'link', entity: catalog, target: named('File') },
  ],
  'catalog-management': [
    { op: 'create', entity: catalog },
    { op: 'update', entity: catalog },
    { op: 'attributes', entity: catalog },
    { op: 'link', entity: catalog, target: readable },
    { op: 'action', entity: catalog },
  ],
  'bulk-data': [
    { op: 'bulk', entity: catalog },
    { op: 'job', entity: named('Job') },
  ],
  admin: [{ op: '*', entity: any }],
};

export const GROUP_INFO: Record<Group, string> = {
  'catalog-read': 'Find and read catalog data (read-only, always on)',
  'product-enrichment': 'Edit product fields, attribute values and translations; run record actions',
  assets: 'Upload, organise and share files; attach them to records',
  'catalog-management': 'Create and organise catalog records: categories, brands, channels, classifications',
  'bulk-data': 'Bulk create, update and mass update with job tracking',
  admin: 'Everything, including deletion, the data model and system entities',
};

export function parseGroups(value: string | undefined): Set<Group> {
  const names = (value ?? 'catalog-read').split(',').map((s) => s.trim()).filter(Boolean);
  if (names.includes('all')) return new Set(GROUPS);
  for (const name of names) {
    if (!(GROUPS as readonly string[]).includes(name)) {
      throw new Error(`Unknown tool group "${name}". Valid: ${GROUPS.join(', ')}, all`);
    }
  }
  // Every group needs catalog-read: an agent has to find a record before changing it.
  return new Set<Group>(['catalog-read', ...(names as Group[])]);
}

export interface Request {
  op: Op;
  entity: EntityInfo;
  target?: EntityInfo;
  /** Field types being written; unknown keys are passed as undefined. */
  fieldTypes?: (string | undefined)[];
}

export class Policy {
  private readonly grants: Grant[];

  constructor(readonly groups: Set<Group>) {
    this.grants = [...groups].flatMap((g) => GRANTS[g]);
  }

  /** Whether any enabled group can perform op at all; decides which tools are listed. */
  offers(op: Op): boolean {
    return this.grants.some((g) => g.op === op || g.op === '*');
  }

  allows(req: Request): boolean {
    return allows(this.grants, req);
  }

  /** Groups that would allow the request; used in error messages. */
  groupsAllowing(req: Request): Group[] {
    return GROUPS.filter((g) => allows(GRANTS[g], req));
  }
}

function allows(grants: Grant[], { op, entity, target, fieldTypes }: Request): boolean {
  const matching = grants.filter(
    (g) => (g.op === op || g.op === '*') && g.entity(entity) && (!g.target || (target !== undefined && g.target(target))),
  );
  if (matching.some((g) => !g.fieldType)) return true;
  // Field-restricted grants only cover writes where every field has an allowed type.
  return Boolean(fieldTypes?.length) && fieldTypes!.every((t) => matching.some((g) => g.fieldType === t));
}
