<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseEncoded;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\WhereDoesntHave;
use haddowg\JsonApi\Resource\Filter\WhereHas;

final class IeTuneResource extends AbstractResource
{
    public static string $type = 'tunes';

    public function fields(): array
    {
        return [
            Id::make()->numeric(),
            Str::make('title'),
            BelongsToMany::make('mixtapes', 'mixtapes')->inverseOf('items'),
        ];
    }

    public function filters(): array
    {
        return [
            WhereHas::make('mixed', 'mixtapes'),
            WhereDoesntHave::make('unmixed', 'mixtapes'),
        ];
    }
}
