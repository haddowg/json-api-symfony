<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApi\Schema\Profile\CountableProfile;
use haddowg\JsonApi\Schema\Profile\RelationshipQueriesProfile;
use haddowg\JsonApiBundle\Tests\Functional\App\CompositePivot\CvCue;
use haddowg\JsonApiBundle\Tests\Functional\App\CompositePivot\CvMix;
use haddowg\JsonApiBundle\Tests\Functional\App\CompositePivot\CvSong;
use haddowg\JsonApiBundle\Tests\Functional\App\CompositePivot\CvTestKernel;
use PHPUnit\Framework\Attributes\Test;

/**
 * An association entity keyed by its two sides and a position has no single id to pick a
 * member's row by, so the endpoint and the count both match a member by any of its rows.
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
        $entityManager->flush();
        $entityManager->clear();
    }

    #[Test]
    public function aFilteredCountMatchesTheEndpoint(): void
    {
        foreach (['[position]=1' => 1, '[position]=2' => 1, '[position]=3' => 1, '[position]=4' => 0, '[name]=Intro' => 1] as $filter => $total) {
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
