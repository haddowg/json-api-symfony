<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CreateLocation;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\PivotEdge;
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
            // A computed pivot field, so each mark renders through the pivot decorator.
            BelongsToMany::make('marks', 'cl-logs')->readOnly()->fields(
                Str::make('label')->computedUsing(static fn(mixed $edge): string => $edge instanceof PivotEdge && $edge->related instanceof ClLog ? \strtoupper($edge->related->name) : ''),
            ),
        ];
    }
}
