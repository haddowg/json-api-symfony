<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;

/**
 * Reviews, read from an artist through their foreign key.
 */
class AkReviewResource extends AbstractResource
{
    public static string $type = 'ak-reviews';

    public function fields(): array
    {
        return [
            Id::make()->numeric(),
            Str::make('body'),
            Str::make('artistId')->hidden()->readOnly(),
        ];
    }

    public function filters(): array
    {
        return [WhereIdIn::make()];
    }
}
