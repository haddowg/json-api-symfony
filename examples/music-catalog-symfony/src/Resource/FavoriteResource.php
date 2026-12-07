<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Examples\MusicCatalog\Resource;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\MultiPaginator;
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;
use haddowg\JsonApi\Resource\Filter\WhereMorph;
use haddowg\JsonApi\Resource\Filter\WhereSet;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;
use haddowg\JsonApiBundle\Examples\MusicCatalog\DataFixtures\SeedManifest;
use haddowg\JsonApiBundle\Examples\MusicCatalog\Entity\Favorite;

/**
 * The `favorites` resource type, mapped to its backing {@see Favorite} entity.
 *
 * It is the **polymorphic to-one witness** (seam 3): `favoritable`
 * points at a track, album, or artist, and the member's serializer is resolved at
 * runtime from the related object's own type. The Doctrine provider resolves the
 * member from the entity's `targetType`/`targetId` pair onto the non-mapped
 * `$favoritable` property (the example's PolymorphicTest is the **first** Doctrine
 * functional witness of a polymorphic to-one); an empty target renders
 * `data: null`.
 *
 * Re-themed verbatim from core's in-memory
 * {@see https://github.com/haddowg/json-api/blob/main/examples/music-catalog/src/Resource/FavoriteResource.php FavoriteResource}.
 */
#[AsJsonApiResource(entity: Favorite::class)]
final class FavoriteResource extends AbstractResource
{
    public static string $type = 'favorites';

    public function fields(): array
    {
        return [
            // Store-provided id (the example's default): the {@see Favorite} entity is
            // keyed by a database-assigned auto-increment integer, so a plain
            // `Id::make()` sets nothing on create and the DB assigns the id — read back
            // on the `201`.
            Id::make()->example('1'),
            DateTime::make('favoritedAt')->example('2024-06-01T09:30:00+00:00')->readOnlyOnUpdate(),

            // Default relation reader: `user` reads the ManyToOne straight off the
            // entity. The target type is `public-profiles`, not `users`: `favorites`
            // lives on the default server and `users` is admin-only, so a relation
            // naming it here would expose `GET /favorites/{id}/user` to a type this
            // server has no serializer for. The curated {@see PublicProfileResource}
            // view of the same User row is the type the default surface can serve; the
            // member name stays `user`, so the endpoint path is unchanged.
            BelongsTo::make('user', 'public-profiles'),
            // The polymorphic to-one: a custom relation resolver reads the resolved
            // `favoritable` member off the entity (the provider fills it from the
            // targetType/targetId pair). This is the one and only extractUsing in the
            // example — the natural place a polymorphic to-one needs a custom resolver.
            //
            // Include safeguard A: `favoritable` is `cannotBeIncluded()`
            // — a polymorphic to-one whose members span types with no shared include
            // vocabulary, so a client reaches it through the related/relationship
            // endpoints (`/favorites/{id}/favoritable`) rather than `?include`. Its
            // linkage and endpoints still render; only `?include=favoritable` is a 400.
            //
            // identifiedByColumns() names the two columns holding the stored pair, so the
            // linkage renders from them and the `favoritable` filter below can compare
            // them in a query.
            MorphTo::make('favoritable', ['tracks', 'albums', 'artists'])
                ->identifiedByColumns(type: 'targetType', id: 'targetId')
                ->extractUsing(static fn(mixed $favorite): ?object => $favorite instanceof Favorite ? $favorite->favoritable : null)
                ->cannotBeIncluded(),
        ];
    }

    public function filters(): array
    {
        return [
            // filter[favoritable][type]=albums&filter[favoritable][id]=1: favorites of
            // that album, compared on the stored pair without loading the target.
            WhereMorph::make('favoritable')
                ->describedAs('Favorites of this resource, or of any resource of the type when no id is sent.')
                ->example(['type' => 'albums', 'id' => ['1']]),
            // An undated favorite is left out unless the client asks for it, with
            // filter[dated]=false, or for both, with filter[dated]=true,false.
            WhereSet::make('dated', 'favoritedAt')
                ->default(true)
                ->describedAs('Whether the favorite records when it was made. Undated favorites are left out unless asked for.'),
            // The admin server holds favorites as a remote type and reads them by id, and
            // a user's favorites one page per user, partitioned by `user`.
            WhereIdIn::make(),
            WhereIdIn::make('user')->acceptsList(),
        ];
    }

    public function sorts(): array
    {
        return [
            SortByField::make('favoritedAt')->describedAs('By when the favorite was made.'),
        ];
    }

    /**
     * Pages by number by default, or by cursor with `page[kind]=cursor`, and cuts one page
     * per user for `page[partition]=user`. The admin server reads a user's favorites a
     * cursor page at a time, passing the cursors this server mints back to it.
     */
    public function pagination(?PaginatorInterface $serverDefault): PaginatorInterface
    {
        return MultiPaginator::make(
            PagePaginator::make()->withMaxPerPage(SeedManifest::MAX_PER_PAGE),
            CursorPaginator::make()->withMaxPerPage(SeedManifest::MAX_PER_PAGE),
        )->default('page')->partitionableBy('user');
    }
}
