<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;

/**
 * Tapes, whose id is a Symfony `uuid` alternate key.
 */
class AkTapeResource extends AbstractResource
{
    public static string $type = 'ak-tapes';

    public function fields(): array
    {
        return [
            Id::make('identifier')->uuid(),
            Str::make('label'),
        ];
    }

    public function filters(): array
    {
        return [WhereIdIn::make()];
    }
}
