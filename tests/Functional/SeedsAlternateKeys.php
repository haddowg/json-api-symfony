<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey\AkFixtures;
use haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey\AkLabel;
use haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey\AkPlay;
use haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey\AkPlaylist;
use haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey\AkPlaylistEntry;
use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\CollectingLogger;

/**
 * Seeds {@see AkFixtures} into a Doctrine kernel, the rows whose keys the database assigns
 * one at a time, so they get the keys the in-memory graph gives them.
 */
trait SeedsAlternateKeys
{
    protected function afterBoot(): void
    {
        $entityManager = $this->seededEntityManager();
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $graph = AkFixtures::graph();
        foreach ([...$graph['artists'], ...$graph['labels'], ...$graph['albums'], ...$graph['venues']] as $row) {
            $row->id = $row instanceof AkLabel ? $row->id : null;
            $entityManager->persist($row);
            $entityManager->flush();
        }
        foreach ([...$graph['stations'], ...$graph['tapes'], ...$graph['plays'], ...$graph['pins'], ...$graph['playlists'], ...$graph['reviews'], ...$graph['credits']] as $row) {
            $entityManager->persist($row);
        }
        $entityManager->flush();
        $entityManager->clear();
    }

    /**
     * Stores pairs naming an artist primary key no row holds: play 9's subject, and a
     * link row of the empty playlist 2.
     */
    protected function seedDanglingPairs(): void
    {
        $entityManager = $this->seededEntityManager();
        $entityManager->persist(new AkPlay(9, 'ak-artists', '99'));
        $playlist = $entityManager->find(AkPlaylist::class, 2);
        \assert($playlist instanceof AkPlaylist);
        $playlist->entries->add(new AkPlaylistEntry($playlist, 'ak-artists', '99'));
        $entityManager->flush();
        $entityManager->clear();
    }

    /**
     * Asserts each read of a dangling pair is a 500 that logs which pair dangles, and each
     * read of a pair whose row the caller can't see is not.
     */
    protected function assertDanglingPairsAreServerErrors(): void
    {
        $this->seedDanglingPairs();
        $logger = static::getContainer()->get('logger');
        \assert($logger instanceof CollectingLogger);

        $reads = [
            'subject' => ['/ak-plays/9', '/ak-plays/9?include=subject', '/ak-plays/9?include=origin', '/ak-plays/9/subject', '/ak-plays/9/relationships/subject', '/ak-plays/9/relationships/origin', '/ak-plays', '/ak-plays?include=subject'],
            'entries' => ['/ak-playlists/2', '/ak-playlists/2?include=entries', '/ak-playlists/2/entries', '/ak-playlists/2/relationships/entries', '/ak-playlists'],
            'queued' => ['/ak-playlists/2/relationships/queued'],
        ];
        foreach ($reads as $relation => $paths) {
            foreach ($paths as $path) {
                $logger->reset();
                $response = $this->handle($path);
                self::assertSame(500, $response->getStatusCode(), $path . ': ' . $response->getContent());
                $logged = \implode("\n", $logger->messages('error'));
                $parent = \str_starts_with($path, '/ak-plays') ? 'ak-plays' : 'ak-playlists';
                // A play renders both of its pairs, so either may be the first to fail.
                $named = $relation === 'subject' ? '(subject|origin)' : $relation;
                self::assertMatchesRegularExpression(\sprintf('/Relation "%s" of type "%s" stores a pair naming the "ak-artists" primary key "99", which no row holds, so it has no id to render\\. Fix or remove the stored pair\\./', $named, $parent), $logged, $path);
            }
        }

        // Writing the relation reads its current pairs.
        $response = $this->handle('/ak-playlists/2/relationships/entries', 'POST', ['data' => [['type' => 'ak-artists', 'id' => AkFixtures::ADA]]]);
        self::assertSame(500, $response->getStatusCode(), (string) $response->getContent());

        // A row the caller can't see is no fault: it renders nothing, as before.
        foreach (['/ak-plays/4', '/ak-plays/4?include=subject,origin', '/ak-plays/4/subject', '/ak-plays/4/relationships/origin', '/ak-playlists/1?include=entries', '/ak-playlists/1/entries'] as $path) {
            $response = $this->handle($path);
            self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());
            self::assertStringNotContainsString(AkFixtures::HIDDEN, (string) $response->getContent(), $path);
        }
    }

    private function seededEntityManager(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }
}
