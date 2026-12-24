<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\PivotEdge;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereDoesntHave;

/**
 * Playlists, whose `items` link rows name a track by either of two stored types, and whose
 * `samples` rows hold the sample's code.
 */
final class IrPlaylistResource extends AbstractResource
{
    public static string $type = 'playlists';

    public const array TYPES = ['track' => 'tracks', 'song' => 'tracks', 'episode' => 'episodes', 'mix' => 'mixes', 'clip' => 'clips'];

    public function fields(): array
    {
        $types = match (IrKernel::$variant) {
            'undeclared-member' => \array_slice(self::TYPES, 2),
            'servers' => self::TYPES + ['show' => 'shows'],
            default => self::TYPES,
        };
        $items = MorphToMany::make('items', \array_values(\array_unique($types)))
            ->through(IrKernel::$variant === 'unmapped-rows' ? IrUnmappedRow::class : IrPlaylistItem::class)
            ->identifiedByRows(owner: IrKernel::$variant === 'owner-field' ? 'note' : 'playlist', type: 'itemType', id: IrKernel::$variant === 'incomparable-key' ? 'id' : 'itemId', typeMap: $types)
            ->fillUsing(static fn(mixed $playlist): mixed => $playlist)
            ->fields(
                Integer::make('position'),
                DateTime::make('addedAt')->readOnly(),
                Str::make('note')->hidden(static fn(mixed $member): bool => $member instanceof IrTrack && $member->id === 2),
                Str::make('caption')->computedUsing(static fn(PivotEdge $edge): string => self::name($edge->parent) . ' > ' . self::name($edge->related) . ' @' . (\is_scalar($edge->pivot['position'] ?? null) ? (string) $edge->pivot['position'] : '?')),
            )
            ->positionedBy('position')
            ->withFilters(Where::make('minPosition', 'pivot.position', '>='));
        if (\str_starts_with(IrKernel::$variant, 'forward-secured')) {
            $items->security(read: 'false');
        }
        if (IrKernel::$variant === 'forward-hidden') {
            $items->hidden();
        }

        return [
            Id::make()->numeric(),
            Str::make('name')->sortable(),
            IrKernel::$variant === 'not-by-rows' ? HasMany::make('items', 'tracks') : $items,
            MorphToMany::make('samples', ['samples'])
                ->through(IrCrateEntry::class)
                ->identifiedByRows(owner: 'owner', type: 'kind', id: 'code', typeMap: ['sample' => 'samples', 'loop' => 'samples'])
                ->fillUsing(static fn(mixed $playlist): mixed => $playlist)
                ->storesAlternateKeys()
                ->fields(Integer::make('gain')),
            ...IrKernel::$variant === 'encoded' ? [BelongsTo::make('leadClip', 'clips')] : [],
        ];
    }

    public function filters(): array
    {
        return [
            Where::make('name'),
            ...IrKernel::$variant === 'encoded' ? [
                Where::make('leadPlaylist', 'name')->through('leadClip.playlists'),
                WhereDoesntHave::make('leadUnlisted', 'playlists')->through('leadClip'),
            ] : [],
        ];
    }

    private static function name(mixed $end): string
    {
        return match (true) {
            $end instanceof IrPlaylist => $end->name,
            $end instanceof IrTrack, $end instanceof IrEpisode, $end instanceof IrMix, $end instanceof IrClip => $end->title,
            default => '?',
        };
    }
}
