<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Examples\MusicCatalog\Resource;

use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Constraint\Comparison;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\BelongsToBuilder;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Boolean;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Slug;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Field\Uuid;
use haddowg\JsonApi\Resource\Filter\DateRange;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;
use haddowg\JsonApiBundle\Examples\MusicCatalog\Entity\Playlist;
use haddowg\JsonApiBundle\Examples\MusicCatalog\Hook\HookAbortException;
use haddowg\JsonApiBundle\Examples\MusicCatalog\Hydrator\PlaylistHydrator;
use haddowg\JsonApiBundle\Hook\HookContext;
use haddowg\JsonApiBundle\Hook\ResourceLifecycleHooksInterface;
use haddowg\JsonApiBundle\Hook\ResourceLifecycleHooksTrait;

/**
 * The `playlists` resource type, mapped to its backing {@see Playlist} entity.
 *
 * It is the **hydrator-override witness**: `hydrator:
 * PlaylistHydrator::class` delegates writes to a hand-written hydrator (with a
 * bound constructor arg, proving DI resolution) while this resource still
 * serializes reads.
 *
 * It is also the **UUID id-strategy** demonstrator (docs/validation.md):
 * `Id::make()->uuid()->generated()->build()` keys the {@see Playlist} on a string UUID the
 * *app* mints when a create omits the id, while the custom hydrator additionally
 * accepts a well-formed client `id` (the `uuid()` format both pins the route `{id}`
 * shape and validates a client-supplied id on the wire).
 *
 * It is the **per-type lifecycle-hook witness**: by
 * implementing {@see ResourceLifecycleHooksInterface} (with no-op defaults from
 * {@see ResourceLifecycleHooksTrait}) and overriding two hooks it opts into the
 * lifecycle seam *without registering a subscriber* — the built-in
 * {@see \haddowg\JsonApiBundle\EventListener\ResourceHookSubscriber} routes the
 * matching events to these methods. {@see beforeCreate()} mutates the entity (a
 * before hook runs before the flush, so the change persists); {@see beforeDelete()}
 * is a guard that aborts by throwing. The cross-cutting *event* twin of this seam
 * lives on {@see \haddowg\JsonApiBundle\Examples\MusicCatalog\EventListener\AuditLogSubscriber}.
 *
 * It is finally the **declarative-authorization witness**: the
 * `securityDelete`/`securityUpdate` expressions on the attribute gate two
 * operations through Symfony Security, evaluated at the lifecycle hooks by the
 * bundle's built-in {@see \haddowg\JsonApiBundle\Security\ResourceSecuritySubscriber}.
 *  - `securityDelete: "is_granted('ROLE_ADMIN')"` — only an admin may delete a
 *    playlist (a role gate);
 *  - `securityUpdate: "is_granted('EDIT', object)"` — only a playlist's *owner* may
 *    update it, delegating to {@see \haddowg\JsonApiBundle\Examples\MusicCatalog\Security\PlaylistOwnerVoter}
 *    (`object` is the loaded playlist, an ownership gate).
 * Create and read carry no expression, so they stay ungated (anyone may create or
 * read). A denial throws before the persister runs — nothing is written — and the
 * route-scoped ExceptionListener renders a JSON:API `403` (or `401` when
 * unauthenticated). See `docs/authorization.md`.
 *
 * The `owner` relation extends this to **per-relation security**:
 * the playlist is publicly readable, but the full owner reference is privileged, so
 * the relation declares `security(read: "is_granted('ROLE_ADMIN')")` — its
 * related/relationship read endpoints become admin-only, OVERRIDING the parent's
 * (ungated) read, while the curated `publicOwner` view of the same User stays open.
 *
 * It is finally the **pivot witness**: alongside the plain
 * `belongsToMany` `tracks` (a bare join table, no pivot columns), it declares a
 * second `belongsToMany` `orderedTracks` to the same `tracks` type backed by the
 * {@see \haddowg\JsonApiBundle\Examples\MusicCatalog\Entity\PlaylistEntry}
 * association entity, whose `position`/`addedAt` columns render as each member's
 * `meta.pivot` and are recognised as `?filter`/`?sort` keys on that relation's
 * related endpoint. `position` is declared a **writable** pivot field (so it is set
 * and reordered through the linkage `meta` on a write), while `addedAt` is
 * `readOnly()` (server-owned, stamped by the entity's `#[ORM\PrePersist]`). See
 * `docs/relationships.md` and the example README.
 *
 * Field/relation declarations are re-themed from core's in-memory
 * {@see https://github.com/haddowg/json-api/blob/main/examples/music-catalog/src/Resource/PlaylistResource.php PlaylistResource}:
 * a UUID id; a read-only `slug` derived from `title` by the custom hydrator; a
 * `belongsTo` owner; a plain `belongsToMany` `tracks`; and the pivot-backed
 * `belongsToMany` `orderedTracks`, both paginating two-per-page.
 *
 * The type is served on both servers because {@see TrackResource} is (a track's
 * `playlists` relation exposes `GET /tracks/{id}/playlists`, which returns playlist
 * resource objects) and because a user's `playlists` relation does the same under
 * `/admin`. This class serves the default server, where `owner` is read-only, and
 * {@see PlaylistAdminResource} extends it to serve the admin server, where `owner` stays
 * writable. Each server reads only its own class's attribute, so the admin class
 * repeats this one.
 */
#[AsJsonApiResource(
    entity: Playlist::class,
    server: ['default'],
    hydrator: PlaylistHydrator::class,
    securityUpdate: "is_granted('EDIT', object)",
    securityDelete: "is_granted('ROLE_ADMIN')",
    tags: ['Library'],
    // Deleting a playlist needs an admin scope on top of the write scope the app's
    // resolver gives every playlist write.
    operationScopes: ['delete' => ['library:write', 'library:admin']],
)]
class PlaylistResource extends AbstractResource implements ResourceLifecycleHooksInterface
{
    use ResourceLifecycleHooksTrait;

    public static string $type = 'playlists';

    public function fields(): array
    {
        return [
            // A UUID id: the app mints a v4 UUID via generated() when a create omits
            // the id, and the custom hydrator also accepts a well-formed client UUID
            // (uuid() pins the route shape and validates a wire id).
            Id::make()->example('0b9e3c34-2f4e-4c1a-9a57-6d3b2a1f8c10')->uuid()->generated()->build(),
            Str::make('title')->example('Road trip')->required()->guaranteed(),
            // Derived from title by the custom hydrator, so read-only on the wire. The
            // entity column is a non-null string, so a read always carries a value.
            Slug::make('slug')->readOnly()->guaranteed(),
            Boolean::make('public')->example(true)->default(false)->guaranteed()->build(),
            Uuid::make('externalId')->example('5f1d7c2e-8a4b-4e6f-9c3d-2b1a0e9f8d7c')->nullable(),

            // Default relation reader: `owner` reads the ManyToOne and `tracks` the
            // ManyToMany straight off the entity associations. `tracks` is a PLAIN
            // join table, so it carries no pivot data (see `orderedTracks` below for
            // the pivot-bearing variant).
            //
            // `owner` targets the admin-only `users` type — the full record — and is
            // therefore **linkage-only**: `withoutRelatedEndpoint()` drops
            // `GET /playlists/{id}/owner` and its `related` link, because `users` is not
            // registered on the default server and an endpoint returning a `users`
            // resource object cannot be served there. A linkage `{type: users, id}`
            // asserts no shape, so it stands on its own; an admin client dereferences it
            // at `/admin/users/{id}`. This is the third resolution the projector offers,
            // worked in the demo — see `docs/relationships.md`.
            //
            // It is the **per-relation security** witness: the playlist
            // itself is publicly readable, but WHO owns it (the full user reference) is
            // privileged, so the relation declares its own read gate — `security(read:
            // "is_granted('ROLE_ADMIN')")`. Its relationship read endpoint becomes
            // admin-only, OVERRIDING the (ungated) parent, while `publicOwner` below — the
            // curated public view of the same User — stays open. A relation thus authorizes
            // independently of the resource it hangs off. See `docs/authorization.md`.
            //
            // `users` is not registered on the default server either, so the OpenAPI
            // examples there have no users id to build its linkage from. `exampleId()`
            // names one. For the same reason a default-server client has no user id to
            // write, so {@see owner()} declares it read-only here and
            // {@see PlaylistAdminResource} keeps it writable on the admin server.
            $this->owner(),
            // The **one-entity-two-types** witness: a SECOND relation reading the SAME
            // `owner` ManyToOne column (`storedAs('owner')`) but declaring its target as
            // the curated `public-profiles` type ({@see PublicProfileResource}, the same
            // User entity exposed as a public view). A monomorphic relation renders its
            // targets as the declared type regardless of what else the entity could be,
            // so `publicOwner` linkage is `{type: public-profiles, id}` and
            // `?include=publicOwner` expands the User as a public profile (display name
            // only) — on the default server, where `users` is not exposed. This is the
            // public-facing owner reference; `owner` above is the admin one. Choosing a
            // relationship's target type is exactly the `make()` type `'…'`. See
            // `docs/resources.md` ("One entity, two resource types").
            //
            // It is also the renamed-relation witness: `withUriFieldName()` serves it at
            // `/playlists/{id}/public-owner` and `/playlists/{id}/relationships/public-owner`,
            // and its links and the OpenAPI paths name that segment. The member name and
            // `?include=publicOwner` keep the relation name, and a request to the old
            // `publicOwner` segment is still answered. See `docs/routing.md`.
            BelongsTo::make('publicOwner', 'public-profiles')->storedAs('owner')->withUriFieldName('public-owner'),
            BelongsToMany::make('tracks', 'tracks')
                ->paginate(PagePaginator::make()->withDefaultPerPage(2))
                // Countable: the related-collection endpoint emits
                // a total over the many-to-many scope, and ?withCount=tracks activates
                // the relationship-object meta.total on a playlist.
                ->countable(),

            // The pivot witness. `orderedTracks` is the same
            // far `tracks` type, but backed by the PlaylistEntry association entity
            // that carries the `position`/`addedAt` pivot columns a plain join table
            // cannot. Declaring fields() (real FieldInterface definitions) makes the
            // Doctrine adapter render them as each member's meta.pivot, recognise them
            // as ?filter/?sort keys on this relation's related endpoint, AND upsert
            // the writable ones from the linkage meta on a write — auto-detecting
            // PlaylistEntry (the only to-many on Playlist whose target also has a
            // ManyToOne to Track), so no ->through() override is needed. `position` is
            // writable (set/reordered via meta); `addedAt` is readOnly (server-owned).
            // `extractUsing` maps the parent's entries to their far tracks for the
            // relationship-linkage endpoint.
            BelongsToMany::make('orderedTracks', 'tracks')
                ->fields(
                    // `position` is REQUIRED-on-create: a genuinely-new member must
                    // carry it (an absent position on a new row is a 422, never a DB
                    // NOT-NULL 500). On an existing-member partial update the omitted
                    // position is preserved from the MERGED stored row — no false 422 — so a
                    // required field need not be re-sent to
                    // re-assert a member.
                    Integer::make('position')->example(1)->required()->guaranteed()->min(1)->build(),
                    // A second WRITABLE pivot field constrained `weight >= position` —
                    // a cross-pivot-field rule. On a partial update it evaluates over
                    // the MERGED pivot (an incoming `weight` compared against the stored
                    // `position`), so `weight` may be set without re-sending `position`.
                    Integer::make('weight')->example(2)->compareWith('position', Comparison::GreaterThanOrEqual)->build(),
                    DateTime::make('addedAt')->example('2024-06-01T09:30:00+00:00')->readOnly()->guaranteed()->build(),
                )
                // Pivot filters are AUTHOR-DECLARED via the `pivot.` column prefix: a filter
                // whose column starts with `pivot.` targets
                // the association-entity join, with the value cast auto-resolved from the
                // pivot field backing the stripped column. `?filter[position]=2` keeps the
                // member at pivot position 2; `?sort=position` still works zero-config (a
                // pivot SORT auto-derives). Declaring the field alone no longer wires the
                // filter — declare each pivot filter you want to expose.
                //
                // `->integer()` is worth the keystrokes even though the pivot field above
                // already says `Integer`. The value cast is resolved by THIS bundle from
                // the `pivot.` prefix, which core knows nothing about — a prefix is an
                // ORM convention, not a core one — so the OpenAPI projector cannot read a
                // type off `pivot.position` the way it would off a plain column, and
                // without the constraint the documented value falls back to a plain
                // `string` rather than the integer it really is.
                //
                // `filter[addedAt]` reaches the same pivot row through `->through('pivot')`,
                // the pivot row of the relation the filter runs under, so the range reads the
                // `addedAt` pivot field as declared: an RFC 3339 range, typed in the document
                // from the field, on the related and relationship endpoints and in
                // `relatedQuery[orderedTracks][filter]`.
                ->withFilters(
                    Where::make('position', 'pivot.position')->integer(),
                    Where::make('weight', 'pivot.weight')->integer(),
                    DateRange::make('addedAt', 'addedAt')->through('pivot')->describedAs('When the track was added to the playlist.'),
                )
                ->extractUsing(static function (mixed $playlist): array {
                    // The generic engine instantiates the entity without its
                    // constructor, so on a freshly-created playlist
                    // the `entries` collection is uninitialized rather than empty —
                    // isset() reads it safely (the 201 create response serializes this
                    // relation before any entry exists).
                    if (!$playlist instanceof Playlist || !isset($playlist->entries)) {
                        return [];
                    }

                    $tracks = [];
                    foreach ($playlist->entries as $entry) {
                        if ($entry->track !== null) {
                            $tracks[] = $entry->track;
                        }
                    }

                    return $tracks;
                })
                // Deliberately NOT countable() — `orderedTracks` is the example's
                // non-countable pivot witness: its related endpoint paginates
                // count-free (no meta.page.total, no `last`) and ?withCount=orderedTracks
                // is a 400 (RelationCountTest). The countable pivot witness is
                // `playlists.tracks` (the plain belongsToMany).
                ->paginate(PagePaginator::make()->withDefaultPerPage(2)),
        ];
    }

    /**
     * The `owner` relation as the default server serves it: read-only, since `users` is
     * admin-only and a client of this server cannot name a user.
     */
    protected function owner(): BelongsToBuilder
    {
        return BelongsTo::make('owner', 'users')
            ->security(read: "is_granted('ROLE_ADMIN')")
            ->withoutRelatedEndpoint()
            ->exampleId('1')
            ->readOnly();
    }

    /**
     * A **mutating before-create** hook: stamp an `externalId` for a create that
     * omitted one. A before hook runs with the entity mutable and *before* the
     * persister flush, so the value is durably persisted — a follow-up read returns
     * it. (A real app would mint a deterministic external reference; here it derives
     * a stable token from the minted id so the test can assert it.)
     */
    public function beforeCreate(object $entity, HookContext $context): void
    {
        \assert($entity instanceof Playlist);

        // The generic engine instantiates the entity without its constructor, so a column the
        // write body omitted is uninitialized rather than
        // its constructor default — isset() reads that safely.
        if (!isset($entity->externalId) || $entity->externalId === '') {
            $entity->externalId = 'ext-' . $entity->id;
        }
    }

    /**
     * A **before-delete guard**: refuse to delete a playlist that still references
     * tracks, aborting with a `409` the route-scoped ExceptionListener renders. A
     * before hook throwing a {@see \haddowg\JsonApi\Exception\JsonApiExceptionInterface}
     * aborts the operation — nothing is deleted. An empty playlist deletes normally.
     */
    public function beforeDelete(object $entity, HookContext $context): void
    {
        \assert($entity instanceof Playlist);

        if (!$entity->tracks->isEmpty()) {
            throw HookAbortException::conflict('Cannot delete a playlist that still has tracks.');
        }
    }
}
