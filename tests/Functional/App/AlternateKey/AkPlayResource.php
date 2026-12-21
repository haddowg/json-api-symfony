<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;
use haddowg\JsonApi\Resource\Filter\WhereMorph;

/**
 * Plays, whose subject pair holds the subject's primary key.
 */
class AkPlayResource extends AbstractResource
{
    public static string $type = 'ak-plays';

    public function fields(): array
    {
        return [
            Id::make()->numeric(),
            MorphTo::make('subject', ['ak-artists', 'ak-albums', 'ak-labels', 'ak-venues'])
                ->identifiedByColumns(type: 'subjectType', id: 'subjectId')
                ->nullable(),
            BelongsTo::make('album', 'ak-albums')->nullable(),
        ];
    }

    public function filters(): array
    {
        return [WhereIdIn::make(), WhereMorph::make('subject')];
    }
}
