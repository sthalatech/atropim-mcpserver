"""Tool groups: business-level bundles of permissions enabled per deployment and per client.

Each group grants operations on classes of entities. AtroPIM's own ACL still applies on top.
"""

from __future__ import annotations

from collections.abc import Callable, Iterable
from dataclasses import dataclass, field
from typing import Literal

GROUPS = ("catalog-read", "product-enrichment", "assets", "catalog-management", "bulk-data", "admin")

Op = Literal["read", "create", "update", "attributes", "link", "action", "upload", "share", "bulk", "job", "delete"]

# catalog: business data. reference: the data model (attributes, units...). system: users, jobs, config.
EntityClass = Literal["catalog", "reference", "system"]


@dataclass(frozen=True)
class EntityInfo:
    name: str
    cls: EntityClass
    has_attributes: bool = False


Selector = Callable[[EntityInfo], bool]


@dataclass(frozen=True)
class Grant:
    op: Op | Literal["*"]
    entity: Selector
    # For link: the related entity must match.
    target: Selector | None = None
    # For update: only fields of this type.
    field_type: str | None = None


REFERENCE = frozenset({
    "Association", "Attribute", "AttributeGroup", "AttributePanel", "AttributeRule", "Classification",
    "ClassificationAttribute", "Country", "FileType", "Language", "Locale", "Measure", "Store", "Unit",
})

# Entities without ACL (auth tokens, roles, layouts, ...) are always system; these have ACL but are still admin-only.
SYSTEM = frozenset({
    "Action", "ActionExecution", "ActionExecutionLog", "ActionHistoryRecord", "ActionSetLinker", "Cluster",
    "ClusterItem", "Consolidation", "DataPipeline", "EmailTemplate", "ExportConfiguratorItem", "ExportFeed",
    "ExportHttpHeader", "ExportJob", "ImportConfiguratorItem", "ImportFeed", "ImportHttpHeader", "ImportJob",
    "ImportJobLog", "Job", "LayoutProfile", "Matching", "MatchingRule", "NotificationProfile", "NotificationRule",
    "NotificationTemplate", "Prefix", "PreviewTemplate", "ScheduledJob", "Selection", "SelectionItem", "Sharing",
    "Storage", "Team", "Translation", "User", "UserProfile", "Workflow", "WorkflowRule", "WorkflowStage",
    "WorkflowTransition", "WorkflowTransitionRule",
})

# Sessions and stored credentials. Refused for every group, admin included: an agent never needs them,
# and AtroCore returns some secrets (OAuth tokens of Connection) in plain text fields.
SECRET = frozenset({"AuthLogRecord", "AuthToken", "Connection"})


def is_secret(e: EntityInfo | None) -> bool:
    return e is not None and e.name in SECRET


def classify(name: str, scope: dict) -> EntityClass:
    if scope.get("acl") is not True or name in SYSTEM:
        return "system"
    return "reference" if name in REFERENCE else "catalog"


def _any(e: EntityInfo) -> bool:
    return True


def _catalog(e: EntityInfo) -> bool:
    return e.cls == "catalog"


def _readable(e: EntityInfo) -> bool:
    return e.cls != "system"


def _enrichable(e: EntityInfo) -> bool:
    return _catalog(e) and (e.name == "Product" or e.has_attributes)


def _named(*names: str) -> Selector:
    return lambda e: e.name in names


GRANTS: dict[str, list[Grant]] = {
    "catalog-read": [Grant("read", _readable)],
    "product-enrichment": [
        Grant("update", _enrichable),
        Grant("attributes", _enrichable),
        Grant("action", _enrichable),
    ],
    "assets": [
        Grant("upload", _named("File")),
        Grant("share", _named("File")),
        Grant("update", _named("File", "Folder")),
        Grant("create", _named("Folder")),
        Grant("update", _catalog, field_type="file"),
        Grant("link", _catalog, target=_named("File")),
    ],
    "catalog-management": [
        Grant("create", _catalog),
        Grant("update", _catalog),
        Grant("attributes", _catalog),
        Grant("link", _catalog, target=_readable),
        Grant("action", _catalog),
    ],
    "bulk-data": [Grant("bulk", _catalog), Grant("job", _named("Job"))],
    "admin": [Grant("*", _any)],
}

GROUP_INFO = {
    "catalog-read": "Find and read catalog data (read-only, always on)",
    "product-enrichment": "Edit product fields, attribute values and translations; run record actions",
    "assets": "Upload, organise and share files; attach them to records",
    "catalog-management": "Create and organise catalog records: categories, brands, channels, classifications",
    "bulk-data": "Bulk create, update and mass update with job tracking",
    "admin": "Everything, including deletion, the data model and system entities",
}


def parse_groups(value: str | Iterable[str] | None) -> frozenset[str]:
    names = value.split(",") if isinstance(value, str) else list(value or ["catalog-read"])
    names = [n.strip() for n in names if n.strip()] or ["catalog-read"]
    if "all" in names:
        return frozenset(GROUPS)
    for name in names:
        if name not in GROUPS:
            raise ValueError(f'Unknown tool group "{name}". Valid: {", ".join(GROUPS)}, all')
    # Every group needs catalog-read: an agent has to find a record before changing it.
    return frozenset({"catalog-read", *names})


@dataclass(frozen=True)
class Request:
    op: Op
    entity: EntityInfo
    target: EntityInfo | None = None
    # Field types being written; None for unknown fields.
    field_types: tuple[str | None, ...] = field(default=())


def _allows(grants: Iterable[Grant], req: Request) -> bool:
    if is_secret(req.entity) or is_secret(req.target):
        return False
    matching = [
        g for g in grants
        if g.op in (req.op, "*")
        and g.entity(req.entity)
        and (g.target is None or (req.target is not None and g.target(req.target)))
    ]
    if any(g.field_type is None for g in matching):
        return True
    # Field-restricted grants only cover writes where every field has an allowed type.
    return bool(req.field_types) and all(any(g.field_type == t for g in matching) for t in req.field_types)


class Policy:
    def __init__(self, groups: Iterable[str]):
        self.groups = frozenset(groups)
        self._grants = [g for name in GROUPS if name in self.groups for g in GRANTS[name]]

    def offers(self, op: Op) -> bool:
        """Whether any enabled group can perform op at all; decides which tools are listed."""
        return any(g.op in (op, "*") for g in self._grants)

    def allows(self, req: Request) -> bool:
        return _allows(self._grants, req)

    def groups_allowing(self, req: Request) -> list[str]:
        """Groups that would allow the request; used in error messages."""
        return [name for name in GROUPS if _allows(GRANTS[name], req)]
