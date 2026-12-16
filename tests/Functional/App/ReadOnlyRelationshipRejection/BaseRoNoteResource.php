<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ReadOnlyRelationshipRejection;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * Every to-one is the stored `partner` under another name and rule: `owner` is never
 * writable, `origin` only on create, `reviewer` only on update, `sponsor` unless the
 * request carries `X-Locked: 1`, and `secret` is hidden as well as read-only. `children`
 * refuses a full replacement, and `lockedChildren` is the same set, read-only on update
 * too. `title` must be at least three characters and `author` is a read-only attribute.
 */
abstract class BaseRoNoteResource extends AbstractResource
{
    public static string $type = 'roNotes';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('title')->minLength(3),
            Str::make('author')->readOnly(),
            BelongsTo::make('partner', 'roNotes')->nullable(),
            BelongsTo::make('owner', 'roNotes')->storedAs('partner')->nullable()->readOnly(),
            BelongsTo::make('origin', 'roNotes')->storedAs('partner')->nullable()->readOnlyOnUpdate(),
            BelongsTo::make('reviewer', 'roNotes')->storedAs('partner')->nullable()->readOnlyOnCreate(),
            BelongsTo::make('sponsor', 'roNotes')->storedAs('partner')->nullable()
                ->readOnly(static fn(JsonApiRequestInterface $request): bool => $request->getHeaderLine('X-Locked') === '1'),
            BelongsTo::make('secret', 'roNotes')->storedAs('partner')->nullable()->hidden()->readOnly(),
            HasMany::make('children', 'roNotes')->cannotReplace(),
            HasMany::make('lockedChildren', 'roNotes')->storedAs('children')->cannotReplace()->readOnlyOnUpdate(),
        ];
    }
}
