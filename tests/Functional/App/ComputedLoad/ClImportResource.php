<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad;

use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

/**
 * Imports with computed relations of every shape the batch load covers: a lazy
 * association (`creator`), references by id with and without identifier meta (`author`,
 * `watcher`), a to-many of references (`reviewers`, and `pagedReviewers` cut to a first
 * page of one), a reference into a scoped type (`team`), a polymorphic to-one that may be
 * empty or of an undeclared type (`subject`), a reference with a composite key whose id
 * is another column (`badge`), and one a read expression withholds (`secret`). `folder` is a
 * plain association whose `owner` and `contents` are computed in turn.
 */
#[AsJsonApiResource(readOnly: true)]
final class ClImportResource extends AbstractResource
{
    public static string $type = 'cl-imports';

    public function __construct(private readonly ClLookup $lookup) {}

    public function filters(): array
    {
        return [Where::make('name')];
    }

    public function fields(): array
    {
        $name = static fn(mixed $import, mixed $related): array => ['name' => $related instanceof ClUser || $related instanceof ClTeam ? $related->name : null];

        return [
            Id::make(),
            Str::make('name')->sortable(),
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
                ->identifierMeta($name)
                ->countable()
                ->withData()
                ->readOnly(),
            HasMany::make('pagedReviewers', 'cl-users')
                ->extractUsing(function (mixed $import): array {
                    ClCalls::count('pagedReviewers');

                    return $import instanceof ClImport
                        ? \array_values(\array_filter(\array_map($this->lookup->user(...), $import->reviewerIds)))
                        : [];
                })
                ->paginate(PagePaginator::make()->withDefaultPerPage(1))
                ->withData()
                ->readOnly(),
            BelongsTo::make('team', 'cl-teams')
                ->extractUsing(function (mixed $import): ?object {
                    ClCalls::count('team');

                    return $import instanceof ClImport ? $this->lookup->team($import->teamId) : null;
                })
                ->identifierMeta($name)
                ->readOnly(),
            MorphTo::make('subject', ['cl-users', 'cl-teams'])
                ->extractUsing(function (mixed $import): ?object {
                    ClCalls::count('subject');
                    if (!$import instanceof ClImport) {
                        return null;
                    }

                    // A user, nothing, or a folder: a type the relation doesn't declare.
                    return match ($import->id % 3) {
                        1 => $this->lookup->user($import->id),
                        2 => null,
                        default => $import->folder,
                    };
                })
                ->readOnly(),
            BelongsTo::make('badge', 'cl-badges')
                ->extractUsing(function (mixed $import): ?object {
                    ClCalls::count('badge');

                    return $import instanceof ClImport ? $this->lookup->badge($import->id, 'gold') : null;
                })
                ->readOnly(),
            // Withheld from import 2's readers by its own read expression.
            BelongsTo::make('secret', 'cl-users')
                ->extractUsing(function (mixed $import): ?object {
                    ClCalls::count('secret');

                    return $import instanceof ClImport ? $this->lookup->user($import->id) : null;
                })
                ->identifierMeta($name)
                ->security(read: 'object.id != 2')
                ->readOnly(),
            BelongsTo::make('folder', 'cl-folders')->readOnly(),
        ];
    }
}
