<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CreateLocation;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * Notes serve every operation.
 */
class ClNoteResource extends AbstractResource
{
    public static string $type = 'cl-notes';

    public function fields(): array
    {
        return [
            Id::make()->allowClientId(),
            Str::make('name'),
            HasMany::make('logs', 'cl-logs')->readOnly(),
        ];
    }
}
