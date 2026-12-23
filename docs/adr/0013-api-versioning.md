# ADR-0013 — API Versioning Strategy

**Status**: Accepted
**Date**: 2026-05-27

## Context

When breaking changes are needed (field rename, removed endpoint, changed semantics),
clients need time to migrate. We need a clear versioning strategy.

## Decision

**URI prefix versioning** (`/v1/`, `/v2/`): different versions are separate controller classes
with independent routes.

NeNe's explicit routing makes this natural — no framework magic required.

Deprecated versions MUST emit `Deprecation: true` + `Sunset` + `Link` headers (RFC 8594)
via `ApiDeprecation::sendHeaders()` in `preAction()`.

## Alternatives considered

| Option | Why rejected |
|--------|--------------|
| Accept header versioning | Invisible in logs/URLs; complex for clients |
| Query parameter (`?v=2`) | Cache-polluting; easy to forget |

## Consequences

- Breaking changes require a new controller class (low coupling).
- Clients get machine-readable deprecation signals.
- Multiple versions can coexist indefinitely (each is its own route group).

## Addendum 2026-12-23: How the decision maps to the dispatcher

The decision above is unchanged. The reason given for it, "NeNe's explicit routing", does not describe how NeNe works: there is no route table. `Nene\Xion\Dispatcher` turns the first URL segment into a controller name and the second into an action name. The decision is therefore implemented as one controller class per version, `V1Controller` and `V2Controller`, so that `GET /v1/notes` calls `V1Controller::notesGetRest()`. A `routes.php` file and subfolders such as `class/controller/v1/` are not used. See `docs/development/api-versioning.md`.
