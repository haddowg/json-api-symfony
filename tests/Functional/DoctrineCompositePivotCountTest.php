<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApi\Schema\Profile\CountableProfile;
use haddowg\JsonApi\Schema\Profile\RelationshipQueriesProfile;
use haddowg\JsonApiBundle\Tests\Functional\App\CompositePivot\CvCue;
use haddowg\JsonApiBundle\Tests\Functional\App\CompositePivot\CvHost;
use haddowg\JsonApiBundle\Tests\Functional\App\CompositePivot\CvMix;
use haddowg\JsonApiBundle\Tests\Functional\App\CompositePivot\CvSong;
use haddowg\JsonApiBundle\Tests\Functional\App\CompositePivot\CvTake;
use haddowg\JsonApiBundle\Tests\Functional\App\CompositePivot\CvTestKernel;
use PHPUnit\Framework\Attributes\Test;

/**
 * An association entity keyed by its two sides and more columns picks a member's row by those
 * columns, so the endpoint, an include and the count all read the same one.
 */
final class DoctrineCompositePivotCountTest extends JsonApiFunctionalTestCase
{
    protected static function getKernelClass(): string
    {
        return CvTestKernel::class;
    }

    protected function afterBoot(): void
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $mix = new CvMix(1, 'Night');
        $twice = new CvSong(1, 'Intro');
        $once = new CvSong(2, 'Outro');
        foreach ([$mix, $twice, $once, new CvCue($mix, $twice, 1), new CvCue($mix, $once, 2), new CvCue($mix, $twice, 3)] as $entity) {
            $entityManager->persist($entity);
        }
        $host = [1 => new CvHost(1), 2 => new CvHost(2)];
        foreach ([...$host, new CvTake($mix, $twice, $host[2], 1, 'later host'), new CvTake($mix, $twice, $host[1], 2, 'later deck'), new CvTake($mix, $twice, $host[1], 1, 'kept'), new CvTake($mix, $once, $host[2], 1, 'only')] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();
        $entityManager->clear();
    }

    #[Test]
    public function aFilteredCountMatchesTheEndpoint(): void
    {
        foreach (['[position]=1' => 1, '[position]=2' => 1, '[position]=3' => 0, '[position]=4' => 0, '[name]=Intro' => 1] as $filter => $total) {
            $listed = $this->read('/cv-mixes/1/songs?filter' . $filter)['data'] ?? null;
            self::assertIsArray($listed);
            self::assertCount($total, $listed, $filter);

            foreach (['', '&include=songs'] as $include) {
                $document = $this->read('/cv-mixes?withCount=songs&relatedQuery[songs][filter]' . $filter . $include);
                $mixes = $document['data'] ?? null;
                self::assertIsArray($mixes);
                $mix = $mixes[0] ?? null;
                self::assertIsArray($mix);
                $relationships = $mix['relationships'] ?? null;
                self::assertIsArray($relationships);
                $songs = $relationships['songs'] ?? null;
                self::assertIsArray($songs);
                self::assertSame(['total' => $total], $songs['meta'] ?? null, $filter . $include);
            }
        }
    }

    #[Test]
    public function everyReadRendersTheRowWithTheLowestKey(): void
    {
        foreach (['songs' => [1 => ['position' => 1], 2 => ['position' => 2]], 'takes' => [1 => ['note' => 'kept'], 2 => ['note' => 'only']]] as $relation => $pivots) {
            foreach (['/cv-mixes/1/' . $relation, '/cv-mixes/1/' . $relation . '?page[size]=1', '/cv-mixes/1/relationships/' . $relation] as $path) {
                $expected = \str_contains($path, 'size') ? [1 => $pivots[1]] : $pivots;
                self::assertSame($expected, $this->pivots($this->read($path)['data'] ?? null), $path);
            }
            foreach (['/cv-mixes?include=' . $relation, '/cv-mixes/1?include=' . $relation] as $path) {
                $data = $this->read($path)['data'] ?? null;
                self::assertIsArray($data);
                $mix = $data[0] ?? $data;
                self::assertIsArray($mix);
                $relationships = $mix['relationships'] ?? null;
                self::assertIsArray($relationships);
                $member = $relationships[$relation] ?? null;
                self::assertIsArray($member);
                self::assertSame($pivots, $this->pivots($member['data'] ?? null), $path);
            }
        }
    }

    #[Test]
    public function aPivotSortReadsTheRowWithTheLowestKey(): void
    {
        self::assertSame([1, 2], \array_keys($this->pivots($this->read('/cv-mixes/1/songs?sort=position')['data'] ?? null)));
        self::assertSame([2, 1], \array_keys($this->pivots($this->read('/cv-mixes/1/songs?sort=-position')['data'] ?? null)));
    }

    /**
     * Each member's `meta.pivot`, by its id, in the order listed.
     *
     * @return array<int, mixed>
     */
    private function pivots(mixed $members): array
    {
        self::assertIsArray($members);
        $pivots = [];
        foreach ($members as $member) {
            self::assertIsArray($member);
            self::assertIsNumeric($member['id'] ?? null);
            $meta = $member['meta'] ?? null;
            self::assertIsArray($meta);
            $pivots[(int) $member['id']] = $meta['pivot'] ?? null;
        }

        return $pivots;
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $path): array
    {
        $response = $this->handle($path, extraServer: [
            'HTTP_ACCEPT' => 'application/vnd.api+json;profile="' . CountableProfile::URI . ' ' . RelationshipQueriesProfile::URI . '"',
        ]);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());

        return $this->decode($response);
    }
}
