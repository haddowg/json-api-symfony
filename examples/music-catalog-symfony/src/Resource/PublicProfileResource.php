<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Examples\MusicCatalog\Resource;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;
use haddowg\JsonApiBundle\Examples\MusicCatalog\Entity\User;
use haddowg\JsonApiBundle\Operation\Operation;

/**
 * The `public-profiles` resource type — a curated, public-facing **second view of
 * the same {@see User} entity** the admin-only `users` resource exposes.
 *
 * This is the worked example for **one entity backing two JSON:API resource
 * types**. Both this resource and {@see UserResource} declare
 * `#[AsJsonApiResource(entity: User::class)]`: the type→entity map the bundle
 * builds only rejects one type mapping to two entities, never two types mapping to
 * one entity, so both `users` and `public-profiles` resolve the same row through
 * the same provider (the Doctrine reference here, the in-memory witness in the
 * bundle's dual-provider conformance suite). A type is always supplied by context —
 * the route for primary data, a relation's `make()` type declaration for linkage —
 * so the same `User` is rendered as `users` under `/admin/users/1` and as
 * `public-profiles` under `/public-profiles/1`, each its own fields and serializer.
 *
 * Where `users` is admin-only (`server: 'admin'`) and exposes the full record —
 * email, birth date, last-seen IP, the write-only credential — this view renders only
 * what a public profile should: the display name. The private columns are simply never
 * declared here, so no sparse fieldset, include, or relationship can resurface them;
 * the curation is the field inventory, not a runtime filter.
 *
 * It is registered on both servers. The default surface is where it earns its keep —
 * it is the only User view a default-server client can reach. It joins the `admin`
 * server because {@see PlaylistResource} does, and a playlist's `publicOwner` relation
 * exposes `GET /playlists/{id}/public-owner`, which returns a `public-profiles`
 * resource object wherever playlists are served.
 *
 * It is **read-only**: the operation allow-list omits create/update/delete (a
 * public profile is mutated through the `users` admin resource), so only
 * `GET /public-profiles` and `GET /public-profiles/{id}` are routed. The relation
 * that targets it — {@see PlaylistResource}'s `publicOwner` — therefore renders
 * `public-profiles` linkage and includes the curated resource, without exposing a
 * write surface for it.
 *
 * See `docs/resources.md` ("One entity, two resource types") for the pattern.
 */
#[AsJsonApiResource(
    entity: User::class,
    server: ['default', 'admin'],
    operations: [Operation::FetchCollection, Operation::FetchOne],
    tags: ['Library'],
    // A user can hide their profile; then no one reads it, directly or through a relation.
    securityRead: "not (object.preferences['hideProfile'] ?? false)",
)]
final class PublicProfileResource extends AbstractResource
{
    public static string $type = 'public-profiles';

    public function fields(): array
    {
        return [
            Id::make()->example('1'),
            // The ONLY public attribute. The User entity's email / birthDate /
            // preferences / lastSeenIp / password columns are deliberately NOT
            // declared, so this view can never render them — the same row, a
            // strictly narrower projection than `users`.
            Str::make('displayName')->example('Ada')->sortable()->guaranteed(),
            // The user's favorites, read by the favorites' `user` key. The default server
            // owns favorites; the admin server reads them from it as a remote type, so a
            // path such as `favorites.user.favorites` crosses back to the owner.
            HasMany::make('favorites', 'favorites', 'user')->readOnly()->exampleId('1'),
        ];
    }

    /**
     * Object-aware getType so this resource can participate as a relation target
     * resolved by class: a real {@see User} is a `public-profiles` here.
     */
    public function getType(mixed $object): string
    {
        return $object instanceof User ? 'public-profiles' : '';
    }
}
