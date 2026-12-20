<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CreateLocation;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\SingletonContext;

/**
 * The lobby singleton is read and updated at `/lobby`.
 */
class ClLobbyResource extends AbstractResource
{
    public static string $type = 'cl-lobbies';

    public static string $uriType = 'lobby';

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
