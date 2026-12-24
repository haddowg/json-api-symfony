<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CompositePivot;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;

final class CvSongResource extends AbstractResource
{
    public static string $type = 'cv-songs';

    public function fields(): array
    {
        return [Id::make()->numeric(), Str::make('name')];
    }

    public function filters(): array
    {
        return [Where::make('name')];
    }
}
