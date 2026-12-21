<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Filter\WhereMorph;

/**
 * Pins, whose item pair holds the item's alternate key.
 */
class AkPinResource extends AbstractResource
{
    public static string $type = 'ak-pins';

    public function fields(): array
    {
        return [
            Id::make()->numeric(),
            MorphTo::make('item', ['ak-artists', 'ak-albums', 'ak-labels', 'ak-venues'])
                ->identifiedByColumns(type: 'itemType', id: 'itemId')
                ->storesAlternateKeys()
                ->nullable(),
        ];
    }

    public function filters(): array
    {
        return [WhereMorph::make('item')];
    }
}
