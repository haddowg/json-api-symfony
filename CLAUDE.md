# CLAUDE.md — executor playbook (json-api-symfony)

Maintenance playbook for `haddowg/json-api-symfony`, read by future Claude Code
sessions (including after compaction or restart). It records the decisions behind
this bundle and the conventions it inherits.

## Project orientation

`haddowg/json-api-symfony` is a **Symfony bundle** that makes
[`haddowg/json-api`](https://github.com/haddowg/json-api) idiomatic in a Symfony
application. The core library is **framework- and storage-agnostic**; this bundle
supplies the framework integration (DI, routing, the request lifecycle) and a
**reference Doctrine ORM data layer**.

Core is developed as a sibling checkout at `../json-api`
(`/Users/gregory.haddow/Sites/json-api`); its own `CLAUDE.md` is the authority on the
library's internals. When the bundle needs a core change, make it in core first (PR +
ADR + tests) and get it green there, then build the bundle against that unreleased core
locally. Both release together in one release pass. Prefer fixing core
over working around it in the bundle, weighed against the compatibility cost.

## Names in docs, tests and fixtures

These packages are public. Write new docs, tests and fixtures in the music catalog's domain or
another neutral one. Never copy names or shapes from a real application you have seen in a bug
report or in its code: its entities, types, fields or routes. Some older docs and tests use an
advertising vocabulary (agencies, advertisers, publishers, user companies). Leave those as they
are, but don't add to them.

## Release passes

A release ships only when its work is complete across every repo it touches: core
(`haddowg/json-api`), the Symfony bundle, the Laravel adapter and json-api-ts. A feature,
enhancement or fix is not released while it has open questions, known bugs or follow-up tasks.
Related work found while building it, in any of those repos, belongs to the same pass. Separate
PRs keep each change small and reviewable and merge when green, but the release PRs wait until
the whole pass is polished.

- Before releasing, every caveat, edge case and deferred item from the pass is either done or
  decided. Each new rule has its consumers in step: documented parameters and the error codes
  they cause, runtime behaviour in both adapters, the TS client types and the MCP.
- Build the adapters against unreleased core locally, so Laravel parity and byte-compatibility
  hold before core releases.
- A generator contract bump ships with codegen and MCP already accepting it, released ahead of
  the documents that carry it.
- Release core, then the bundle, then Laravel, then json-api-ts, approving each release PR's
  workflow runs and reviewing its generated output.
- A released regression that blocks a consumer is fixed as a patch straight away, and it is complete
  too: related bugs or gaps found while fixing it go into the same patch pass across every repo.
- No release PR merges without the maintainer's explicit sign-off, patches and hotfixes included.
  Feature and fix PRs still merge when green; only releases wait.
- Keep an open-items ledger through the pass. Every caveat, open item or "left as is" from an
  agent's report goes on it, and each is either done, with its PR, or decided by the maintainer.
  An item is never closed by accepting it in a reply to an agent: the reply either asks for the fix
  or carries the item to the maintainer.
- Before release, point a real application that consumes the packages at the unreleased versions
  through a path repository, in a worktree and never its main checkout. Boot it, warm its cache,
  and run its static analysis and test suite. When no such application is available, use the
  example applications. A failure blocks the release.
- Every public closure or callable a user implements has a PHPStan fixture analysed with default
  settings, as a user's project would.
- A pull request that changes behaviour for an existing application says so in a sentence the
  changelog keeps.
- When the pass looks complete, bring the maintainer one summary with enough context to decide each
  item: the open-items ledger, the behaviour changes, and the consumer check's results. Nothing
  ships until the maintainer says the pass is done.

## Architecture decisions (the design this bundle implements)

- **DI / discovery.** Resources are Symfony services, discovered by
  autoconfiguration (any `AbstractResource`) plus an optional
  `#[AsJsonApiResource]` attribute for metadata (server assignment, overrides).
  Core's `ResourceRegistry` gains a **lazy container resolver** (reads `::$type`
  statically, constructs via an injected resolver on first use) so registered
  services can have real constructor dependencies.
- **Routing.** A route loader auto-registers the standard JSON:API endpoint set
  per resource; a `Target` resolver builds the `Operation\Target` from route
  defaults. Explicit-route users use the resolver primitive directly. Router-native
  (no catch-all path parsing).
- **Lifecycle = kernel listeners (NOT core's PSR-15 middleware).**
  `kernel.request` negotiates + parses + resolves the operation and calls
  **`Server::dispatch()`** (core's PSR-15-bypassing entry point); `kernel.view`
  renders the response value object to HttpFoundation; `kernel.exception` renders
  errors. This requires core's lifecycle *logic* (negotiation, validation,
  rendering) be drivable **without instantiating any `Middleware\*` class**.
- **Errors.** The `kernel.exception` listener is **route-scoped** (acts only when
  the matched route carries the bundle's marker) and **owns all errors** on
  JSON:API routes: core exceptions natively, `HttpExceptionInterface` mapped by
  status (firewall 401/403, routing 404), everything else 500. Debug meta gated on
  `kernel.debug`; unexpected errors logged via Symfony's logger.
- **Multi-server / versioning.** Architecture is **N-server-capable, single-server
  optimized**: one API needs no `servers:` block (implicit `default` server);
  server selection is a `_jsonapi_server` route default.
- **Validation.** First-class **Symfony Validator bridge**: translate core
  `ConstraintInterface` VOs → Symfony `Constraint`s, validate on create/update in
  the hydration path, map violations → JSON:API `422` with `source.pointer`.
  `When` and the date bounds (`After`/`Before`/`Between`) via `Callback`; a custom
  constraint VO (attached with core's `constrain()`) via a class-keyed
  `ConstraintTranslatorInterface` extension point. Core's
  opis JSON-Schema validation is wired as an optional dev/CI toggle.
- **Data layer = Provider/Persister SPI, Doctrine reference impl.** The generic
  CRUD handler is storage-agnostic over a bundle `DataProvider` (fetch one /
  collection) + `DataPersister` (create / update / delete / relationship-mutate),
  resolved per type. Doctrine implements them, composing core's
  `FilterHandlerInterface` / `SortHandlerInterface`. An **in-memory provider** is
  kept as a test double + conformance witness so findings stay attributable.
- **Handler model.** Per-type operation-handler dispatch is the foundation; the
  **generic Doctrine CRUD handler is the capstone**, built as a *refactor* of the
  proven per-type handlers over the SPI (not a speculative greenfield build).
- **Capability composition.** A JSON:API type is assembled from **independent,
  optional capabilities** — serializer, hydrator, relations, provider, persister —
  any combination supported, **nothing coupled to `AbstractResource`** (which stays
  pure sugar bundling serializer + hydrator + relations): need no read endpoints and
  you need no provider; no writes, no hydrator/persister. A per-type operation
  allow-list gates which CRUD endpoints exist and the route loader emits only the
  allowed routes.

[`CONTEXT.md`](CONTEXT.md) is the glossary of the bundle's own terms; core terms
live in core's `CONTEXT.md`. Record bundle architecture decisions as ADRs under `docs/adr/` — follow
[`docs/adr/ADR-FORMAT.md`](docs/adr/ADR-FORMAT.md) (a short title stating the
decision, then 1–3 sentences of *why*).

## Tooling & conventions (inherited from core)

```bash
composer test       # PHPUnit (attributes only, no annotations)
composer phpstan    # PHPStan level 9, then the hook fixtures at PHPStan's defaults
composer cs-check   # PHP-CS-Fixer, PER-CS 2.0
```

- **Namespace** `haddowg\JsonApiBundle\` (matches core's lowercase `haddowg\`
  vendor segment). Bundle class: `haddowg\JsonApiBundle\JsonApiBundle` (an
  `AbstractBundle`).
- **Conventional Commits** for every commit and **PR title** (PRs squash-merged;
  release-please drives versioning). Mark a breaking change with `!` or a
  `BREAKING CHANGE:` footer. PR descriptions read as external-contributor prose — no
  "What/Why" headings, no reference to internal planning. Follow
  `~/.claude/references/commits.md` and `~/.claude/references/pull-requests.md`.
  Rebase with `--force-with-lease`.
- **Generated DQL aliases and parameters start with `jsonapi_`, one stem per kind**
  (`jsonapi_sortexpr_`, `jsonapi_order_`, `jsonapi_keyset_` and so on). Before adding one, grep
  `src` for `'jsonapi_` and pick a stem nothing else uses: a reused stem collides when one query
  combines both.
- **CS disables `global_namespace_import`** (same as core): reference global
  classes/functions inline (`\Exception`, `\dirname`), never imported.
- **PHPStan level 9.** Consider adding `phpstan/phpstan-symfony` if container/magic
  false positives appear; not installed in the scaffold.
- **CI** mirrors core (PHP 8.3/8.4/8.5 × lowest/highest).
- **Don't record generator-contract history.** `info.x-generator.contract` is a compatibility
  check for the code generators, not a changelog. When a core release bumps it, document the new
  behaviour as current behaviour; never write which contract or release introduced it ("from
  contract 17…", "every document now carries 18") in `docs/`, this file or a code comment. The
  changelogs record when it arrived.
- **The example's documents are published, not committed.** `php bin/export-specs.php
  [<dir>]` (default `build/specs`) exports the music catalog's OpenAPI and JSON-Schema
  documents for both servers, `versions.json`, and the shared conformance response
  documents under `conformance/`; CI publishes them as
  `@haddowg/json-api-symfony-specs` on GitHub Packages (`.github/workflows/specs.yml`, and
  `publish-specs` in `release-please.yml`). Never commit a copy. The `Generated output`
  job diffs a pull request's documents against its base's and fails until the
  `generated-output` label acknowledges it: read that diff
  ([ADR 0061](docs/adr/0061-the-examples-documents-are-published-not-committed.md)).
- Existing tests are the contract — seed correct data to satisfy them, never edit a
  test to pass. Functional slices run identical conformance assertions against
  **both** the Doctrine (sqlite) and in-memory kernels, so a finding stays
  attributable to the data layer rather than the wiring.
