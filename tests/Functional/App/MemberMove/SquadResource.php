<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\MemberMove;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * `fk-squads`: a type that can be created, taking `fk-items` through their `owner` field,
 * which holds the squad's id.
 */
abstract class SquadResource extends AbstractResource
{
    public static string $type = 'fk-squads';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            HasMany::make('items', 'fk-items', 'owner'),
        ];
    }
}
