<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CreateLocation;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\SingletonContext;

/**
 * The desk singleton is only updated, so `/desk` serves no read.
 */
class ClDeskResource extends AbstractResource
{
    public static string $type = 'cl-desks';

    public static string $uriType = 'desk';

    public static bool $singleton = true;

    public function resolveSingletonId(SingletonContext $context): string
    {
        return '1';
    }

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
        ];
    }
}
