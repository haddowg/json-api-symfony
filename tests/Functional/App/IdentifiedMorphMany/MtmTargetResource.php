<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\IdentifiedMorphMany;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Collection\LinkRows\LinkRowQuery;
use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship;
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;

/**
 * The users again as `targets`, whose `options` are the companies a target may hold,
 * paged by {@see MtmOptionCatalog} through queriedBy(). Only the relationship endpoint
 * serves them; a write records what it sent. `reachableOptions` reads the same catalog
 * with its related endpoint exposed.
 */
final class MtmTargetResource extends AbstractResource
{
    public static string $type = 'targets';

    /**
     * Whether `options` declares its own cursor paginator, which fails the build.
     */
    public static bool $cursor = false;

    public function fields(): array
    {
        $options = MorphToMany::make('options', ['agencies', 'advertisers', 'publishers']);
        if (self::$cursor) {
            $options->paginate(CursorPaginator::make());
        }

        return [
            Id::make(),
            Str::make('name'),
            $options
                ->countable()
                ->queriedBy(static fn(mixed $target, LinkRowQuery $query): CollectionResult => MtmOptionCatalog::page($query))
                ->fields(Str::make('label')->readOnly())
                ->withFilters(Where::make('search'), new MtmAdvertiserFilter())
                ->withSorts(SortByField::make('label'))
                ->defaultSort(new SortDirective(SortByField::make('label'), false))
                ->withoutRelatedEndpoint()
                ->fillUsing(static function (mixed $target, mixed $linkage): mixed {
                    \assert($linkage instanceof ToManyRelationship);
                    $sent = [];
                    foreach ($linkage->resourceIdentifiers as $identifier) {
                        $sent[] = $identifier->type . ':' . $identifier->id;
                    }
                    MtmOptionCatalog::$writes[] = $sent;

                    return $target;
                }),
            MorphToMany::make('reachableOptions', ['agencies', 'advertisers', 'publishers'])
                ->queriedBy(static fn(mixed $target, LinkRowQuery $query): CollectionResult => MtmOptionCatalog::page($query))
                ->withFilters(new MtmAdvertiserFilter())
                ->withSorts(SortByField::make('label')),
        ];
    }
}
