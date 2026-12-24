<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\InverseEncoded\IeCatalog;
use PHPUnit\Framework\Attributes\Test;

/**
 * A filter crossing an inverse relation of a type with an id encoder, whose link rows hold
 * keys, wire ids or both, over the {@see IeCatalog}.
 */
abstract class InverseEncodedConformanceTestCase extends JsonApiFunctionalTestCase
{
    use ReadsDocuments;

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    private static function filters(): iterable
    {
        yield 'linked by neither form' => ['clips?filter[unmixed]=1', ['clip-4', 'clip-5', 'clip-6', 'clip-7']];
        yield 'by the key and by the wire id' => ['clips?filter[mixtapeName]=Dawn', ['clip-1', 'clip-2']];
        yield 'by both forms at once, and under another stored type' => ['clips?filter[mixtapeName]=Dusk', ['clip-3', 'clip-8']];
        yield 'a hidden owner' => ['clips?filter[mixtapeName]=Secret', []];
        yield 'an owner no filter value names' => ['clips?filter[mixtapeName]=Nothing', []];
        yield 'two inverses in a row' => ['clips?filter[shelfName]=Open', ['clip-1', 'clip-2', 'clip-3', 'clip-8']];
        yield 'a hidden second owner' => ['clips?filter[shelfName]=Closed', []];
        yield 'a hidden first owner' => ['clips?filter[shelfName]=Far', []];
        yield 'the second one existing' => ['clips?filter[shelved]=1', ['clip-1', 'clip-2', 'clip-3', 'clip-8']];
        yield 'both the filter and its complement' => ['clips?filter[mixed]=1&filter[unmixed]=1', []];
        yield 'in the middle of a path' => ['reels?filter[mixed]=1', ['1', '2', '4', '5']];
        yield 'in the middle of a path, by name' => ['reels?filter[mixtapeName]=Dusk', ['2', '4']];
        yield 'two in the middle of a path' => ['reels?filter[shelfName]=Open', ['1', '2', '4']];
        yield 'two in the middle of a path, the first owner hidden' => ['reels?filter[shelfName]=Far', []];
        yield 'an encoded owner that is a member itself' => ['mixtapes?filter[shelved]=1', ['mixtape-1', 'mixtape-2']];
        yield 'an encoded owner that is a member of nothing visible' => ['mixtapes?filter[loose]=1', ['mixtape-4']];
        yield 'a plain id' => ['tunes?filter[mixed]=1', ['1']];
        yield 'a plain id linked by nothing visible' => ['tunes?filter[unmixed]=1', ['2', '3']];
    }

    #[Test]
    public function aFilterMatchesEveryFormOfAnId(): void
    {
        foreach (self::filters() as $case => [$path, $expected]) {
            self::assertSame($expected, $this->page($path)[0], $case);
        }
    }

    #[Test]
    public function aFilterAndItsComplementSplitEveryMember(): void
    {
        [$first, $mixed] = $this->page('clips?filter[mixed]=1');
        self::assertSame(['clip-1', 'clip-2', 'clip-3', 'clip-8', 'clip-101', 'clip-102', 'clip-103', 'clip-104', 'clip-105', 'clip-106'], $first);
        self::assertSame(4 + IeCatalog::BULK, $mixed);
        self::assertSame(4, $this->page('clips?filter[unmixed]=1')[1]);
        self::assertSame(8 + IeCatalog::BULK, $this->page('clips')[1]);
        self::assertSame(IeCatalog::BULK, $this->page('clips?filter[mixtapeName]=Bulk')[1]);
        // Bulk is on no visible shelf, so its clips are the ones on a loose mixtape.
        self::assertSame(IeCatalog::BULK, $this->page('clips?filter[onLooseMixtape]=1')[1]);
    }

    #[Test]
    public function aFilterAgreesWithTheRelationItCrosses(): void
    {
        foreach (['clip-1' => ['mixtape-1'], 'clip-2' => ['mixtape-1'], 'clip-3' => ['mixtape-2'], 'clip-4' => [], 'clip-5' => [], 'clip-6' => [], 'clip-7' => [], 'clip-8' => ['mixtape-2'], 'clip-101' => ['mixtape-4']] as $clip => $mixtapes) {
            self::assertSame($mixtapes, $this->page('clips/' . $clip . '/mixtapes')[0], $clip);
        }
    }

    /**
     * @return array{list<string>, mixed} the ids at `$path` and the total it counts
     */
    protected function page(string $path): array
    {
        $response = $this->handle('/' . $path);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());
        $document = $this->decode($response);
        $meta = $document['meta'] ?? null;
        $page = \is_array($meta) ? $meta['page'] ?? null : null;

        return [
            \array_map(fn(mixed $member): string => $this->string($member, 'id'), $this->list($document, 'data')),
            \is_array($meta) ? $meta['total'] ?? (\is_array($page) ? $page['total'] ?? null : null) : null,
        ];
    }
}
