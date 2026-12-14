<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Examples\MusicCatalog\Resource;

use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Constraint\Comparison;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Boolean;
use haddowg\JsonApi\Resource\Field\Date;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\Decimal;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Map;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Contains;
use haddowg\JsonApi\Resource\Filter\DateRange;
use haddowg\JsonApi\Resource\Filter\Range;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereHas;
use haddowg\JsonApi\Resource\Filter\WhereThrough;
use haddowg\JsonApi\Resource\Link\ActionLink;
use haddowg\JsonApi\Resource\Link\DeclaredLink;
use haddowg\JsonApi\Resource\MetaContext;
use haddowg\JsonApi\Resource\RequestMetaContext;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;
use haddowg\JsonApiBundle\Examples\MusicCatalog\Entity\Album;
use haddowg\JsonApiBundle\Examples\MusicCatalog\Model\AlbumStatus;
use haddowg\JsonApiBundle\Examples\MusicCatalog\Query\FullTextSearch;

/**
 * The `albums` resource type, mapped to its backing {@see Album} entity.
 *
 * It is the **multi-server witness**: `server: ['default', 'admin']`
 * exposes it on BOTH the default surface (`/albums`) and the named `admin` surface
 * (`/admin/albums`), each route resolving its own `Server` (distinct `base_uri` in
 * the rendered links).
 *
 * Field/relation declarations are re-themed from core's in-memory
 * {@see https://github.com/haddowg/json-api/blob/main/examples/music-catalog/src/Resource/AlbumResource.php AlbumResource}:
 * default includes by override ({@see getDefaultIncludedRelationships()}), a
 * directional `CompareField` (availableUntil GreaterThan availableFrom), and a
 * `Map` with a read-only child. The one Doctrine-specific divergence: where core's
 * in-memory app spreads the `releaseInfo` Map across flat `label`/`catalogueNumber`
 * columns, here it round-trips through a single JSON `releaseInfo` column via the
 * Map-level extract/fill hooks (the pattern the bundle's Doctrine infra already
 * proves for a nested object stored as one JSON value).
 */
#[AsJsonApiResource(entity: Album::class, server: ['default', 'admin'], tags: ['Catalog'])]
final class AlbumResource extends AbstractResource
{
    public static string $type = 'albums';

    public function fields(): array
    {
        return [
            Id::make()->example('1'),
            Str::make('title')->example('Abbey Road')->required()->guaranteed()->maxLength(200)->sortable(),
            Decimal::make('averageRating')->example(4.5)->readOnly()->nullable(),
            // Cover artwork — read-only on the CRUD path; only the Raw-input `artwork`
            // upload action ever fills it. Surfaced here so the upload's
            // side-effect is observable through a normal fetch.
            Str::make('artwork')->example('/uploads/artwork/1.png')->readOnly()->nullable(),
            // Closure bound: no future release dates, resolved at validation time so
            // it reflects "now" per request. Hydrated values normalise to UTC.
            DateTime::make('releasedAt')->example('1969-09-26T00:00:00+00:00')
                ->before(static fn(): \DateTimeImmutable => new \DateTimeImmutable())
                ->useTimezone('UTC')
                ->sortable(),
            Boolean::make('explicit')->example(false)->guaranteed(),
            // Backed-enum attribute: `->enum(AlbumStatus::class)`
            // constrains `status` to the enum's backing values and keeps the enum
            // class-string, so the OpenAPI projection emits a reusable, *described*
            // `#/components/schemas/AlbumStatus` component the docs viewer renders.
            Str::make('status')->example('released')
                ->enum(AlbumStatus::class)
                ->guaranteed()
                ->sortable()
                ->describedAs('Where the album sits in its release lifecycle.'),
            Date::make('availableFrom')->example('2024-01-01')->nullable(),
            // Directional CompareField: the operator reads `availableUntil >
            // availableFrom` — this field is the LEFT operand.
            Date::make('availableUntil')->example('2026-12-31')
                ->nullable()
                ->compareWith('availableFrom', Comparison::GreaterThan),
            // The `releaseInfo` Map round-trips through a single JSON column (rather
            // than flat columns), via the Map-level extract/fill hooks. The child
            // constraints still cascade to /data/attributes/releaseInfo/<child>
            // (catalogueNumber is read-only, so it never hydrates). The read value
            // renders through the children, so each example comes from the children
            // its schema shows and a write's leaves the read-only one out.
            Map::make('releaseInfo')->nullable()->fields(
                Str::make('label')->example('Apple Records'),
                Str::make('catalogueNumber')->example('PCS 7088')->readOnly(),
            )->extractUsing(static function (mixed $model): mixed {
                $info = $model instanceof Album ? ($model->releaseInfo ?? null) : null;

                return $info === [] ? null : $info;
            })->fillUsing(static function (mixed $model, mixed $value): mixed {
                if ($model instanceof Album) {
                    $info = null;
                    if (\is_array($value)) {
                        $info = [];
                        foreach ($value as $key => $item) {
                            $info[(string) $key] = $item;
                        }
                    }
                    $model->releaseInfo = $info;
                }

                return $model;
            }),

            // Credits keyed by role. A table with one column per role selects only
            // those keys: `fields[albums]=title,credits.producer,credits.engineer`.
            Obj::make('credits')->example(['producer' => 'Nigel Godrich'])->nullable()
                ->additionalProperties(Str::make('*')->example('Nigel Godrich'))
                ->nestedFieldset(pattern: '[a-z][a-z_]*'),

            // Every edition of the album. A discography table showing the format and
            // year of each selects only those keys of every item:
            // `fields[albums]=title,editions.*.format,editions.*.year`.
            ArrayList::make('editions')->nullable()
                ->of(Obj::make('edition')->fields(
                    Str::make('format')->example('CD'),
                    Integer::make('year')->example(1997),
                    Str::make('label')->example('Parlophone'),
                )->nestedFieldset(pattern: 'format|year|label')),

            // Default relation reader: `artist` reads the ManyToOne and `tracks` the
            // OneToMany straight off the entity associations.
            //
            // A relation-scoped `withFilters()` on the TO-ONE `artist` is the witness
            // for null-a-to-one-when-a-relation-filter-excludes-its-target: `filter[name]` (the
            // related `artists.name` column) is reachable on
            // the three to-one read surfaces — `GET /albums/{id}/artist?filter[name]=…`,
            // `…/relationships/artist?filter[name]=…`, and `relatedQuery[artist][filter]
            // [name]=…` on a primary request. When the filter EXCLUDES the album's
            // artist the to-one renders `data: null` (and drops from `included[]`); a
            // `[sort]`/`[page]` on a to-one path stays a 400. Dual-provider.
            BelongsTo::make('artist', 'artists')
                ->withFilters(Where::make('name', 'name')),
            // Relation-scoped filters/sorts: `withFilters`/
            // `withSorts` augment the related-collection endpoint
            // `GET /albums/{id}/tracks` ONLY — they are merged on top of the related
            // `tracks` resource's own vocabulary there, but are absent from the
            // primary `/tracks` collection (its own `like`/`explicit`/`genres`
            // filters and `title`/`trackNumber` sorts are all `/tracks` knows).
            //
            //  - `filter[longerThan]` narrows the album's tracks to those whose
            //    `length_seconds` exceeds the value — a contextual filter that only
            //    makes sense when listing one album's tracks, so it lives on the
            //    relation, not the `tracks` type. Its `->integer()` value constraint
            //    (docs/data-layer.md) is validated before the
            //    related-collection fetch reaches the provider, so a mistyped
            //    `filter[longerThan]=banana` is a clean `400` (`FILTER_VALUE_INVALID`,
            //    `source.parameter`) instead of the provider's unhelpful default on
            //    the integer `length_seconds` column (a silent non-match on sqlite, or
            //    a Doctrine PDO `500` on a strict driver) — and only this
            //    client-supplied value is checked, never an author-set `default()`.
            //  - `sort=duration` orders them by `length_seconds`. Neither `longerThan`
            //    nor `duration` is a `/tracks` key, so `GET /tracks?filter[longerThan]`
            //    or `?sort=duration` is a 400 — proving the scope.
            //
            // Both name an entity column on the RELATED `Track` (the common case), so
            // they apply out of the box through the same criteria the providers
            // already honour. A PIVOT/join-table column (e.g. a many-to-many
            // `position` on `tracks.playlists`) is NOT auto-wired — that needs a
            // custom FilterHandler/SortHandler supplied through the provider seam; the
            // relation's `withFilters`/`withSorts` only names the key.
            HasMany::make('tracks', 'tracks')
                ->paginate(PagePaginator::make()->withDefaultPerPage(2))
                ->withFilters(Where::make('longerThan', 'length_seconds', '>')->integer())
                ->withSorts(SortByField::make('duration', 'length_seconds')->describedAs('The track\'s length in seconds.'))
                // Countable: the related-collection endpoint emits
                // meta.page.total + a last link, and ?withCount=tracks activates the
                // relationship-object meta.total on an album.
                // (A to-many is lazy by default — links-only until loaded/included.)
                ->countable(),
            // The same tracks as the full tracklist. `tracks` keeps the `tracks` type's
            // `explicit=false` default, so it hides an explicit track; `tracklist` drops
            // that default with withoutFilterDefaults('explicit'), so its linkage,
            // includes, counts and both endpoints list every track. The filter stays, so
            // `GET /albums/1/tracklist?filter[explicit]=false` still narrows it, and
            // `/tracks` keeps its default. It is read-only; `tracks` takes the writes.
            HasMany::make('tracklist', 'tracks')
                ->storedAs('tracks')
                ->readOnly()
                ->withoutFilterDefaults('explicit')
                ->countable(),
        ];
    }

    public function filters(): array
    {
        return [
            // WhereHas('tracks'): albums with at least one related track — the Doctrine
            // reference renders this as an EXISTS subquery over the same relation. It is
            // a presence filter, so the document adds that the value is ignored.
            WhereHas::make('tracks')->describedAs('Only albums with at least one track.'),
            // WhereThrough('artist.name'): the constrained-existence DOTTED-TRAVERSAL
            // filter. `filter[artist.name]=Radiohead`
            // keeps albums whose `artist` relation's `name` matches — a portable
            // EXISTS-ANY semi-join that works on BOTH providers (the in-memory provider
            // traverses the object graph; the Doctrine reference renders it as a
            // correlated EXISTS subquery rooted on the related `Artist`, never a
            // fetch-join, so it neither hydrates the relation nor multiplies rows). The
            // wire key carries the dots; the operator defaults to `=`.
            //
            // It declares no value constraint on purpose. `artist.name` is a column on
            // the related Artist, so core will not derive a narrower type through the
            // relationship path and the value documents as the plain
            // `string` a query parameter is on the wire. A constraint would buy a
            // narrower type and a `400` — but every constraint that fits here asserts
            // something narrower than "a string", which an artist name is not, and an
            // invented `pattern` would reject real names to buy a type nobody wanted.
            WhereThrough::make('artist.name'),
            // --- The convenience filter library (docs/doctrine.md). Each is an intent-named strategy that bakes in its operator, value
            // coercion, the matching value constraint, and the OpenAPI value schema +
            // description from one declaration — no hand-wired Where operator.
            //
            // Contains('title'): a case-insensitive substring search —
            // `filter[title]=comput` keeps "OK Computer". The `like` operator (Doctrine
            // `LOWER(...) LIKE '%comput%'`, in-memory `stripos`), wildcards added by the
            // handler, never leaked to the client; the value schema stays a plain string.
            Contains::make('title'),
            // Range('rating', 'averageRating'): a structured numeric range over the
            // `averageRating` column — `filter[rating][min]=9.5` keeps only OK Computer
            // (9.8), `filter[rating][min]=9&filter[rating][max]=9.5` keeps Dummy (9.1).
            // Either bound is optional (a blank `[max]=` is open-ended, never a 400), the
            // value is coerced to a number so the comparison is numeric (not lexical),
            // and on Doctrine it is two push-down `andWhere` predicates on ONE query —
            // no subquery, no N+1. Renders as an OpenAPI `deepObject` parameter.
            Range::make('rating', 'averageRating'),
            // DateRange('releasedAt'): a structured date-time range over `releasedAt` —
            // `filter[releasedAt][min]=1995-01-01T00:00:00Z` keeps OK Computer (1997),
            // `filter[releasedAt][min]=1994-01-01T00:00:00Z&filter[releasedAt][max]=1995-01-01T00:00:00Z`
            // keeps Dummy (1994). Each bound is an RFC 3339 date-time coerced to `\DateTimeImmutable`
            // so the comparison is temporal, a malformed bound is a clean 400, and the
            // bounds project as `string`/`date-time` in the deepObject value schema.
            DateRange::make('releasedAt'),
            // FullTextSearch('q', ['title']): a custom multi-field search filter (the
            // extensible-filter seam) — one `filter[q]` key a UI search box drives across
            // every type, here over the album title. Runs via DoctrineFullTextSearchArm.
            FullTextSearch::make('q', ['title']),
        ];
    }

    /**
     * Newest first by default: with no `?sort` the albums collection is ordered by
     * `releasedAt` descending through the Doctrine sort handler (so OK Computer
     * (1997) precedes Dummy (1994)), keeping the unsorted collection — and its
     * pagination — deterministic. An explicit `?sort=…` overrides this entirely
     * (core docs/sorts.md).
     *
     * @return list<SortDirective>
     */
    public function defaultSort(): array
    {
        return [
            new SortDirective(SortByField::make('releasedAt'), descending: true),
        ];
    }

    /**
     * The `sort` example the OpenAPI document shows on `GET /albums`: newest first,
     * then by title. Without it the document shows the default order.
     *
     * @return list<string>
     */
    public function sortExample(): array
    {
        return ['-releasedAt', 'title'];
    }

    /**
     * A bare declared link: no meta and no static members, so it renders as a plain
     * URL string and the OpenAPI document lists it on `AlbumsResourceLinks`.
     *
     * And the `download` action as a link, only while the album is released: the
     * action builds the href, the condition decides when it shows.
     */
    public function links(): array
    {
        return [
            DeclaredLink::make('store')
                ->describedAs('The album\'s page in the store.')
                ->example('https://store.example.com/albums/1')
                ->hrefUsing(static fn(mixed $album): ?string => $album instanceof Album
                    ? 'https://store.example.com/albums/' . $album->id
                    : null),
            ActionLink::for('download')
                ->when(static fn(Album $album, JsonApiRequestInterface $request): bool => $album->status === AlbumStatus::Released)
                ->describedAs('A short-lived link to the album as CSV, present while the album is released.'),
        ];
    }

    /**
     * A create may say where the album came from; an atomic batch's create must, since a
     * batch is an import. Nothing else carries request meta.
     */
    public function requestDocumentMeta(RequestMetaContext $context): iterable
    {
        if (!$context->is(OperationType::Create)) {
            return [];
        }
        $source = Str::make('source')->in(['web', 'import', 'api'])
            ->describedAs('Where the album was entered.')
            ->example('web');

        return [$context->isAtomic() ? $source->required() : $source];
    }

    /**
     * Each album's resource object `meta` says the year it was released, and a write may
     * leave a note for the catalogue's editors, which the write's hooks read and nothing
     * stores.
     */
    public function resourceMeta(MetaContext $context): iterable
    {
        return [
            Integer::make('releaseYear')->readOnly()->nullable()->example(1969)
                ->describedAs('The year the album was released.')
                ->extractUsing(static fn(Album $album): ?int => $album->releasedAt === null ? null : (int) $album->releasedAt->format('Y')),
            Str::make('editorNote')->writeOnly()->maxLength(500)->example('Remastered edition')
                ->describedAs('A note for the catalogue editors. It is never stored or rendered.'),
        ];
    }

    /**
     * A collection of albums, here or on another type's related endpoint, says how many of
     * its albums are explicit.
     */
    public function documentMeta(OperationType $operation, ?string $relation = null): iterable
    {
        return match ($operation) {
            OperationType::FetchCollection => [
                Integer::make('explicitCount')->required()->min(0)
                    ->describedAs('How many of the albums on this page are marked explicit.')
                    ->example(1)
                    ->extractUsing(static fn(array $albums): int => \count(\array_filter(
                        $albums,
                        static fn(mixed $album): bool => $album instanceof Album && $album->explicit,
                    ))),
            ],
            default => [],
        };
    }

    /**
     * Default includes are realised purely as this override: `GET /albums/1` with
     * no `?include` yields the artist in `included`; an explicit `?include`
     * suppresses it.
     *
     * @return list<string>
     */
    public function getDefaultIncludedRelationships(mixed $object): array
    {
        return ['artist'];
    }

    /**
     * Object-aware so this resource can participate in a polymorphic relation:
     * only a real {@see Album} is an `albums` type.
     */
    public function getType(mixed $object): string
    {
        return $object instanceof Album ? 'albums' : '';
    }
}
