<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CreateLocation;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * Memos are only listed on the default server and serve every operation on `admin`.
 */
abstract class ClMemoResource extends AbstractResource
{
    public static string $type = 'cl-memos';

    public function fields(): array
    {
        return [
            Id::make()->allowClientId(),
            Str::make('name'),
        ];
    }
}
