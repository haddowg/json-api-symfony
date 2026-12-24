<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseEncoded;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereHas;

/**
 * Reels of clips, whose filters cross one inverse in the middle of a path, or two in a row.
 */
final class IeReelResource extends AbstractResource
{
    public static string $type = 'reels';

    public function fields(): array
    {
        return [
            Id::make()->numeric(),
            Str::make('name'),
            HasMany::make('clips', 'clips'),
        ];
    }

    public function filters(): array
    {
        return [
            WhereHas::make('mixed', 'mixtapes')->through('clips'),
            Where::make('mixtapeName', 'name')->through('clips.mixtapes'),
            Where::make('shelfName', 'name')->through('clips.mixtapes.shelves'),
        ];
    }
}
