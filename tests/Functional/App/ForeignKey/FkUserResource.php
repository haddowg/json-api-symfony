<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ForeignKey;

use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship;
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\HasOne;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;
use haddowg\JsonApiBundle\Operation\Operation;

/**
 * `fk-users`, served by {@see FkUserProvider}, whose relations each read through a
 * foreign key on the related type: `items` two a page and countable, `cursorItems` the
 * same items two a cursor page, `featuredItems` the same items rendered `withData()`,
 * `notes`, whose type hides archived notes by a filter default, `secrets`, whose type a
 * Doctrine extension scopes, and the `profile` to-one. `pinned` and `favourite` declare
 * no foreign key, so they read what the model holds. `lockedItems` can't change its members
 * and `readOnlyItems` can't be written at all. `hookedNotes` reads the notes through their
 * foreign key and is written by a fill hook, which records each call and moves nothing. A user is updated only through its
 * relationships.
 */
#[AsJsonApiResource(operations: [Operation::FetchCollection, Operation::FetchOne, Operation::Update])]
final class FkUserResource extends AbstractResource
{
    public static string $type = 'fk-users';

    /**
     * Each `hookedNotes` fill hook call, as its mode and the sent ids.
     *
     * @var list<array{0: ?Mode, 1: list<string|null>}>
     */
    public static array $fills = [];

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            HasMany::make('items', 'fk-items', 'owner')->paginate(PagePaginator::make()->withDefaultPerPage(2))->countable(),
            HasMany::make('cursorItems', 'fk-items', 'owner')->paginate(CursorPaginator::make()->withDefaultSize(2)),
            HasMany::make('featuredItems', 'fk-items', 'owner')->paginate(PagePaginator::make()->withDefaultPerPage(2))->withData(),
            HasMany::make('notes', 'fk-notes', foreignKey: 'owner')->withoutPagination()->countable(),
            HasMany::make('secrets', 'fk-secrets', 'owner')->withoutPagination()->countable(),
            HasOne::make('profile', 'fk-profiles', 'owner'),
            HasMany::make('lockedItems', 'fk-items', 'owner')->cannotChangeMembership(),
            HasMany::make('readOnlyItems', 'fk-items', 'owner')->readOnly(),
            HasMany::make('pinned', 'fk-items')->paginate(PagePaginator::make()->withDefaultPerPage(2)),
            HasOne::make('favourite', 'fk-items'),
            HasMany::make('hookedNotes', 'fk-notes', foreignKey: 'owner')->withoutPagination()
                ->fillUsing(static function (mixed $user, mixed $linkage, array $data): mixed {
                    \assert($linkage instanceof ToManyRelationship);
                    $mode = $data['mode'] ?? null;
                    self::$fills[] = [$mode instanceof Mode ? $mode : null, $linkage->getResourceIdentifierIds()];

                    return $user;
                }),
        ];
    }
}
