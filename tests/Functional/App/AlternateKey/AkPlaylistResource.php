<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\WhereMorph;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;

/**
 * Playlists, whose entries are link rows holding each entry's primary key.
 */
class AkPlaylistResource extends AbstractResource
{
    public static string $type = 'ak-playlists';

    public function fields(): array
    {
        return [
            Id::make()->numeric(),
            Str::make('name'),
            MorphToMany::make('entries', ['ak-artists', 'ak-albums'])
                ->through(AkPlaylistEntry::class)
                ->identifiedByRows(owner: 'playlist', type: 'entryType', id: 'entryId'),
            // The same rows read through a closure.
            MorphToMany::make('queued', ['ak-artists', 'ak-albums'])
                ->queriedBy(static fn(mixed $playlist): CollectionResult => new CollectionResult($playlist instanceof AkPlaylist
                    ? \array_values(\array_map(static fn(AkPlaylistEntry $entry): IdentifiedMember => new IdentifiedMember($entry->entryType, $entry->entryId), \iterator_to_array($playlist->entries, false)))
                    : []))
                ->withoutRelatedEndpoint()
                ->readOnly(),
        ];
    }

    public function filters(): array
    {
        return [WhereMorph::make('entry', 'entries')];
    }
}
