<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseEncoded;

/**
 * Mixtapes Dawn (1), Dusk (2) and Bulk (4), and Secret (3), which is hidden. Shelf Open holds
 * Dawn by its wire id and Dusk by its key, the hidden Closed holds Bulk, and Far only Secret.
 *
 * - Clip 1 is in Dawn by its key and clip 2 by its wire id. Clip 3 is in Dusk by both, and clip
 *   8 by its wire id under the type's other stored value.
 * - Clips 4 and 5 are only in Secret, one by each form. Clips 6 and 7 are in none.
 * - Clips 101 to 2200 are in Bulk by their wire ids.
 * - Dawn's other rows hold ids that decode to nothing, name no clip, or are null.
 */
final class IeCatalog
{
    public const int BULK = 2100;

    /**
     * @return array<string, list<object>> the objects by type, and the link rows under `rows`
     */
    public static function graph(): array
    {
        $reels = \array_map(static fn(int $id): IeReel => new IeReel($id, 'Reel ' . $id), \range(1, 5));
        $clips = [];
        foreach ([1 => 1, 2 => 2, 3 => 2, 4 => 3, 5 => 3, 6 => 1, 7 => 3, 8 => 4] as $id => $reel) {
            $clips[] = new IeClip($id, 'Clip ' . $id, $reels[$reel - 1]);
        }
        $items = [
            [1, 'clip', '1'], [1, 'clip', 'clip-2'], [2, 'clip', '3'], [2, 'cut', 'clip-3'], [2, 'cut', 'clip-8'],
            [3, 'clip', 'clip-4'], [3, 'clip', '5'],
            [1, 'clip', 'clip-'], [1, 'clip', 'garbage'], [1, 'clip', ''], [1, 'clip', '7-seven'], [1, 'clip', 'clip-999999'], [1, 'clip', '888888'], [1, 'clip', null],
            [1, 'tune', '1'], [3, 'tune', '2'], [1, 'tune', 'clip-3'],
        ];
        foreach (\range(101, 100 + self::BULK) as $id) {
            $clips[] = new IeClip($id, 'Clip ' . $id, $reels[4]);
            $items[] = [4, 'clip', 'clip-' . $id];
        }
        foreach ($clips as $clip) {
            $clip->reel?->clips->add($clip);
        }

        $mixtapes = [new IeMixtape(1, 'Dawn'), new IeMixtape(2, 'Dusk'), new IeMixtape(3, 'Secret', true), new IeMixtape(4, 'Bulk')];
        $shelves = [new IeShelf(1, 'Open'), new IeShelf(2, 'Closed', true), new IeShelf(3, 'Far')];
        $rows = [];
        foreach ($items as $index => [$mixtape, $type, $held]) {
            $row = new IeMixtapeItem($index + 1, $mixtapes[$mixtape - 1], $type, $held);
            $row->mixtape->items->add($row);
            $rows[] = $row;
        }
        foreach ([[1, 'mixtape-1'], [1, '2'], [2, 'mixtape-4'], [3, 'mixtape-3']] as $index => [$shelf, $held]) {
            $row = new IeShelfItem($index + 1, $shelves[$shelf - 1], 'mixtape', $held);
            $row->shelf->items->add($row);
            $rows[] = $row;
        }

        return [
            'reels' => $reels,
            'clips' => $clips,
            'tunes' => \array_map(static fn(int $id): IeTune => new IeTune($id, 'Tune ' . $id), [1, 2, 3]),
            'mixtapes' => $mixtapes,
            'shelves' => $shelves,
            'rows' => $rows,
        ];
    }
}
