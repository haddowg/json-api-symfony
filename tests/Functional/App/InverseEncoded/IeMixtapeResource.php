<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseEncoded;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\WhereDoesntHave;
use haddowg\JsonApi\Resource\Filter\WhereHas;

/**
 * An owner of clips that is itself a member of shelves, with an encoded id.
 */
final class IeMixtapeResource extends AbstractResource
{
    public static string $type = 'mixtapes';

    public function fields(): array
    {
        return [
            Id::make()->encodeUsing(new IePrefixEncoder('mixtape-')),
            Str::make('name'),
            MorphToMany::make('items', ['clips', 'tunes'])
                ->through(IeMixtapeItem::class)
                ->identifiedByRows(owner: 'mixtape', type: 'itemType', id: 'itemId', typeMap: ['clip' => 'clips', 'cut' => 'clips', 'tune' => 'tunes'])
                ->fillUsing(static fn(mixed $mixtape): mixed => $mixtape),
            BelongsToMany::make('shelves', 'shelves')->inverseOf('items'),
        ];
    }

    public function filters(): array
    {
        return [
            WhereHas::make('shelved', 'shelves'),
            WhereDoesntHave::make('loose', 'shelves'),
        ];
    }
}
