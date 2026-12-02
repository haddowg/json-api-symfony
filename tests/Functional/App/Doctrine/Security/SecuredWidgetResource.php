<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Doctrine\Security;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

/**
 * The `securedWidgets` resource: a default `is_granted('ROLE_USER')` gates read and
 * update, while per-operation `ROLE_ADMIN` overrides gate create and delete — so the
 * per-operation overrides are exercised independently of the default.
 *
 * It is also the Doctrine twin of the in-memory
 * {@see \haddowg\JsonApiBundle\Tests\Functional\App\Security\InMemorySecuredWidgetResource}
 * for **per-relation security** — a relation
 * authorized independently of its parent. Four self-relations share the `partner`
 * backing, differing only in their gate:
 *  - `partner`       inherits the parent's read/update gate (the baseline);
 *  - `publicPartner` `security(read: false)` — PUBLIC read, MORE permissive than the
 *                    `ROLE_USER` parent (reachable unauthenticated);
 *  - `adminPartner`  `security(read: ROLE_ADMIN)` — admin-only read, MORE restrictive;
 *  - `lockedPartner` `security(mutate: ROLE_ADMIN)` — read inherits, but mutation is
 *                    admin-only, MORE restrictive than the `ROLE_USER` update default.
 */
#[AsJsonApiResource(
    entity: SecuredWidgetEntity::class,
    security: "is_granted('ROLE_USER')",
    securityCreate: "is_granted('ROLE_ADMIN')",
    securityRead: "is_granted('ROLE_USER') and (object.name != 'classified' or is_granted('ROLE_ADMIN'))",
    securityList: "is_granted('ROLE_USER') and not is_granted('ROLE_NO_LIST')",
    securityDelete: "is_granted('ROLE_ADMIN')",
)]
final class SecuredWidgetResource extends AbstractResource
{
    public static string $type = 'securedWidgets';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            // Flattened from the partner, so it reads null when the partner is a row the
            // caller may not read.
            Str::make('partnerName')->storedAs('name')->on('partner'),
            Str::make('exposedPartnerName')->storedAs('name')->on('exposedPartner'),
            Str::make('adminPartnerName')->storedAs('name')->on('adminPartner'),
            BelongsTo::make('partner', 'securedWidgets')->nullable(),
            BelongsTo::make('publicPartner', 'securedWidgets')->storedAs('partner')->nullable()->security(read: false),
            BelongsTo::make('adminPartner', 'securedWidgets')->storedAs('partner')->nullable()->security(read: "is_granted('ROLE_ADMIN')"),
            BelongsTo::make('lockedPartner', 'securedWidgets')->storedAs('partner')->nullable()->security(mutate: "is_granted('ROLE_ADMIN')"),
            HasMany::make('partners', 'securedWidgets')->countable(),
            // Relations that declare their own read permission, which replaces the
            // related type's gates: any user may read these, a reader included, and an
            // exposed partner shows even when it is "classified".
            HasMany::make('exposedPartners', 'securedWidgets')->storedAs('partners')->countable()->security(read: "is_granted('ROLE_USER')"),
            BelongsTo::make('exposedPartner', 'securedWidgets')->storedAs('partner')->nullable()->security(read: "is_granted('ROLE_USER')"),
            // Only an admin may read this one, though any user may list widgets.
            HasMany::make('blockedPartners', 'securedWidgets')->storedAs('partners')->countable()->security(read: "is_granted('ROLE_ADMIN')"),
            // A bool read declares the relation and enforces nothing.
            HasMany::make('publicPartners', 'securedWidgets')->storedAs('partners')->countable()->security(read: false),
            // Eager linkage: a caller the widgets' collection gate refuses gets `eagerPartners`
            // as links alone, so only `openEagerPartners`, which declares a public read,
            // always carries `data`.
            HasMany::make('eagerPartners', 'securedWidgets')->storedAs('partners')->withData(),
            HasMany::make('openEagerPartners', 'securedWidgets')->storedAs('partners')->withData()->security(read: false),
            // Hidden from everyone but an admin, so a non-admin gets a 404 at its endpoints.
            BelongsTo::make('staffPartner', 'securedWidgets')->storedAs('partner')->nullable()->hidden(
                static fn(mixed $model, JsonApiRequestInterface $request): bool => $request->getHeaderLine('Authorization') !== 'Bearer admin',
            ),
            // A pivot relation only an admin may read: its linkage is rebuilt through the
            // pivot resolver, which has to carry the relation authorizer too.
            BelongsToMany::make('adminTags', 'openWidgets')
                ->through(SecuredWidgetTagEntity::class)
                ->fields(Integer::make('position')->build())
                ->extractUsing(static function (mixed $widget): array {
                    if (!$widget instanceof SecuredWidgetEntity || $widget->widgetTags === null) {
                        return [];
                    }

                    return \array_values(\array_filter(\array_map(static fn(SecuredWidgetTagEntity $row): ?OpenWidgetEntity => $row->tag, $widget->widgetTags->toArray())));
                })
                ->withData()
                ->security(read: "is_granted('ROLE_ADMIN')"),
        ];
    }

    /**
     * Filters and sorts reaching through the partner relations, each gated as the
     * relation it walks: the related type's collection gate, or the relation's own read
     * permission.
     */
    public function filters(): array
    {
        return [
            Where::make('viaPartner', 'name')->through('partner'),
            Where::make('viaAdminPartner', 'name')->through('adminPartner'),
            Where::make('viaExposedPartner', 'name')->through('exposedPartner'),
            Where::make('viaPublicPartner', 'name')->through('publicPartner'),
        ];
    }

    public function sorts(): array
    {
        return [
            SortByField::make('byAdminPartner', 'name')->through('adminPartner'),
        ];
    }
}
