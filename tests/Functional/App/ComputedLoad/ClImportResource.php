<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad;

use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

/**
 * Imports with computed relations of every shape the batch load covers: a lazy
 * association (`creator`), references by id with and without identifier meta (`author`,
 * `watcher`), a to-many of references (`reviewers`, and `pagedReviewers` cut to a first
 * page of one), and a reference into a scoped type
 * (`team`). `folder` is a plain association whose `owner` is computed in turn.
 */
#[AsJsonApiResource(readOnly: true)]
final class ClImportResource extends AbstractResource
{
    public static string $type = 'cl-imports';

    public function __construct(private readonly ClLookup $lookup) {}

    public function fields(): array
    {
        $name = static fn(mixed $import, mixed $related): array => ['name' => $related instanceof ClUser || $related instanceof ClTeam ? $related->name : null];

        return [
            Id::make(),
            Str::make('name'),
            BelongsTo::make('creator', 'cl-users')
                ->extractUsing(static function (mixed $import): ?object {
                    ClCalls::count('creator');

                    return $import instanceof ClImport ? $import->creator : null;
                })
                ->identifierMeta($name)
                ->readOnly(),
            BelongsTo::make('author', 'cl-users')
                ->extractUsing(function (mixed $import): ?object {
                    ClCalls::count('author');

                    return $import instanceof ClImport ? $this->lookup->user($import->authorId) : null;
                })
                ->identifierMeta($name)
                ->readOnly(),
            BelongsTo::make('watcher', 'cl-users')
                ->extractUsing(function (mixed $import): ?object {
                    ClCalls::count('watcher');

                    return $import instanceof ClImport ? $this->lookup->user($import->watcherId) : null;
                })
                ->readOnly(),
            HasMany::make('reviewers', 'cl-users')
                ->extractUsing(function (mixed $import): array {
                    ClCalls::count('reviewers');

                    return $import instanceof ClImport
                        ? \array_values(\array_filter(\array_map($this->lookup->user(...), $import->reviewerIds)))
                        : [];
                })
                ->readOnly(),
            HasMany::make('pagedReviewers', 'cl-users')
                ->extractUsing(function (mixed $import): array {
                    ClCalls::count('pagedReviewers');

                    return $import instanceof ClImport
                        ? \array_values(\array_filter(\array_map($this->lookup->user(...), $import->reviewerIds)))
                        : [];
                })
                ->paginate(PagePaginator::make()->withDefaultPerPage(1))
                ->readOnly(),
            BelongsTo::make('team', 'cl-teams')
                ->extractUsing(function (mixed $import): ?object {
                    ClCalls::count('team');

                    return $import instanceof ClImport ? $this->lookup->team($import->teamId) : null;
                })
                ->identifierMeta($name)
                ->readOnly(),
            BelongsTo::make('folder', 'cl-folders')->readOnly(),
        ];
    }
}
