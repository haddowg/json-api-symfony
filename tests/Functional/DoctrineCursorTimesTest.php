<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApiBundle\Tests\Functional\App\CursorTimes\CtCue;
use haddowg\JsonApiBundle\Tests\Functional\App\CursorTimes\CtSet;
use haddowg\JsonApiBundle\Tests\Functional\App\CursorTimes\CtTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\CursorTimes\CtTrack;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A cursor walk sorted by any date or time column visits each row once, in the order one
 * page lists them, when several rows fall within a day. It runs over an entity's columns
 * and an association entity's, in the storage zones UTC and Kolkata.
 */
#[Group('spec:pagination')]
final class DoctrineCursorTimesTest extends JsonApiFunctionalTestCase
{
    /** Each track's instant, by id: five within a day, two of them equal, one the day after, and two null. */
    private const array INSTANTS = [
        1 => '2026-03-01 18:30:00',
        2 => '2026-03-01 09:15:10',
        3 => null,
        4 => '2026-03-01 09:15:09',
        5 => '2026-03-02 08:00:00',
        6 => '2026-03-01 23:59:59',
        7 => '2026-03-01 09:15:10',
        8 => null,
    ];

    private string $zone = 'UTC';

    protected static function getKernelClass(): string
    {
        return CtTestKernel::class;
    }

    protected function setUp(): void
    {
        $this->zone = \date_default_timezone_get();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        \date_default_timezone_set($this->zone);
        parent::tearDown();
    }

    #[Test]
    public function aWalkVisitsEveryRowOnceInOrder(): void
    {
        $problems = [];
        foreach (['UTC', 'Asia/Kolkata'] as $zone) {
            \date_default_timezone_set($zone);
            $this->seed();
            foreach (CtTrack::TIMES as $time) {
                foreach (['', '-'] as $direction) {
                    foreach (['/ct-tracks?sort=' . $direction . $time, '/ct-sets/1/tracks?sort=' . $direction . 'cue' . \ucfirst($time), '/ct-sets/1/relationships/tracks?sort=' . $direction . 'cue' . \ucfirst($time)] as $path) {
                        [$expected] = $this->page($path . '&page[size]=50');
                        self::assertCount(8, $expected, $path);
                        foreach ([1, 3] as $size) {
                            $walked = $this->walk($path . '&page[size]=' . $size);
                            if ($walked !== $expected) {
                                $problems[] = \sprintf('%s %s by %d: %s, not %s', $zone, $path, $size, \implode(',', $walked), \implode(',', $expected));
                            }
                        }
                    }
                }
            }
        }

        self::assertSame([], $problems);
    }

    private function seed(): void
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->clear();
        $tool = new SchemaTool($entityManager);
        $classes = $entityManager->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($classes);
        $tool->createSchema($classes);

        $set = new CtSet(1);
        $entityManager->persist($set);
        foreach (self::INSTANTS as $id => $at) {
            $track = new CtTrack($id, $at);
            $entityManager->persist($track);
            $entityManager->persist(new CtCue($set, $track, $at));
        }
        $entityManager->flush();
        $entityManager->clear();
    }

    /**
     * The ids of the page at `$path` and of each page after it.
     *
     * @return list<string>
     */
    private function walk(string $path): array
    {
        $walked = [];
        for ($next = $path; $next !== null && \count($walked) < 20;) {
            [$ids, $next] = $this->page($next);
            $walked = [...$walked, ...$ids];
        }

        return $walked;
    }

    /**
     * @return array{list<string>, ?string} the page's ids and its next page
     */
    private function page(string $path): array
    {
        $response = $this->handle($path);
        if ($response->getStatusCode() !== 200) {
            return [['status ' . $response->getStatusCode()], null];
        }
        $document = $this->decode($response);
        self::assertIsArray($document['data'] ?? null);
        $ids = [];
        foreach ($document['data'] as $member) {
            self::assertIsArray($member);
            self::assertIsString($member['id'] ?? null);
            $ids[] = $member['id'];
        }
        self::assertIsArray($document['links'] ?? null);
        $next = $document['links']['next'] ?? null;
        $href = \is_array($next) ? $next['href'] ?? null : $next;

        return [$ids, \is_string($href) ? \str_replace('https://example.test', '', $href) : null];
    }
}
