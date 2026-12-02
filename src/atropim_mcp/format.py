"""Shaping AtroPIM responses for an LLM's context window."""

from __future__ import annotations

import re
from typing import Any
from urllib.parse import quote

# Unit-conversion tables AtroCore inlines into every measured field.
# They are derivable from the base value and only cost context.
_NOISE = re.compile(r"(AllUnits|UnitData)$")
_EMPTY = object()


def compact(value: Any) -> Any:
    """Drop nulls, empty strings and collections, ``deleted: false`` and unit tables."""
    out = _compact(value)
    return None if out is _EMPTY else out


def _compact(value: Any) -> Any:
    if isinstance(value, list):
        items = [c for c in (_compact(v) for v in value) if c is not _EMPTY]
        return items or _EMPTY
    if isinstance(value, dict):
        out = {}
        for k, v in value.items():
            if _NOISE.search(k) or (k == "deleted" and v is False):
                continue
            c = _compact(v)
            if c is not _EMPTY:
                out[k] = c
        return out or _EMPTY
    if value is None or value == "":
        return _EMPTY
    return value


def record_link(public_url: str, entity: str, id: str) -> str:
    return f"{public_url}/#{entity}/view/{quote(id, safe='')}"


def list_link(public_url: str, entity: str) -> str:
    return f"{public_url}/#{entity}"


def page(total: int, count: int, offset: int) -> dict[str, Any]:
    has_more = offset + count < total
    out: dict[str, Any] = {"total_count": total, "count": count, "offset": offset, "has_more": has_more}
    if has_more:
        out["next_offset"] = offset + count
    return out
