<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Examples\MusicCatalog\Tests;

use Doctrine\ORM\EntityManagerInterface;
use haddowg\JsonApiBundle\Examples\MusicCatalog\DataFixtures\SeedManifest;
use haddowg\JsonApiBundle\Examples\MusicCatalog\Entity\Favorite;
use haddowg\JsonApiBundle\Examples\MusicCatalog\Entity\User;
use haddowg\JsonApiBundle\Examples\MusicCatalog\Tests\Support\SwitchableOwner;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * The admin server renders `favorites`, which the default server owns, as a remote type
 * (`config/remote/admin/favorites.json`). Its owner is served in process by a second
 * kernel of the application, so each read passes through the owner's own routing,
 * firewall, scopes and query extensions with the caller's forwarded token.
 *
 * The two kernels share one SQLite file. Ada (user 1) has the three seeded favorites and
 * a fourth, private one, which the owner shows to her alone.
 */
#[Group('federation')]
final class FederationTest extends MusicCatalogKernelTestCase
{
    private const string ADA = 'Bearer ' . SeedManifest::OWNER;

    private const string MALLORY = 'Bearer ' . SeedManifest::NON_OWNER;

    private string $database = '';

    protected function setUp(): void
    {
        $this->database = (string) \tempnam(\sys_get_temp_dir(), 'music-catalog-federation-');
        $_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = 'sqlite:///' . $this->database;

        parent::setUp();
    }

    protected function afterBoot(): void
    {
        parent::afterBoot();

        $entityManager = $this->entityManager();
        $ada = $entityManager->find(User::class, 1);
        self::assertInstanceOf(User::class, $ada);
        $entityManager->persist(new Favorite(new \DateTimeImmutable('2024-04-01T09:00:00+00:00'), 'tracks', '1', $ada, private: true));
        $entityManager->flush();
        $entityManager->clear();
    }

    protected function tearDown(): void
    {
        $owner = static::getContainer()->get('music_catalog.catalog_kernel');
        if ($owner instanceof KernelInterface) {
            $owner->shutdown();
        }

        parent::tearDown();

        unset($_ENV['DATABASE_URL'], $_SERVER['DATABASE_URL']);
        @\unlink($this->database);
    }

    #[Test]
    public function aToManyIncludeCrossesTheBoundary(): void
    {
        $response = $this->get('/admin/users/1?include=favorites', self::ADA);
        $document = $this->decode($response);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['1', '2', '3', '4'], $this->linkageIds($this->at($document, 'data', 'relationships', 'favorites', 'data')));

        $included = $this->included($document);
        self::assertSame(['favorites:1', 'favorites:2', 'favorites:3', 'favorites:4'], \array_keys($included));
        self::assertSame(['favoritedAt' => '2024-01-15T10:00:00+00:00'], $this->at($included, 'favorites:1', 'attributes'));
        // The owner's own links, as it rendered them.
        self::assertSame('https://music.example/favorites/1', $this->at($included, 'favorites:1', 'links', 'self', 'href'));
    }

    #[Test]
    public function aToOneIncludeCrossesTheBoundary(): void
    {
        $this->pin('2');

        $response = $this->get('/admin/users/1?include=pinnedFavorite', self::ADA);
        $document = $this->decode($response);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['type' => 'favorites', 'id' => '2'], $this->at($document, 'data', 'relationships', 'pinnedFavorite', 'data'));
        self::assertSame(['favorites:2'], \array_keys($this->included($document)));
    }

    #[Test]
    public function aPathThatLeavesTheOwnerComesBackToThisServer(): void
    {
        $response = $this->get('/admin/users/1?include=favorites.user', self::ADA);
        $document = $this->decode($response);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $included = $this->included($document);
        self::assertArrayHasKey('public-profiles:1', $included);
        self::assertSame(['type' => 'public-profiles', 'id' => '1'], $this->at($included, 'favorites:1', 'relationships', 'user', 'data'));
        // The admin server loaded the profile itself, so it carries the admin server's links.
        self::assertSame('https://admin.music.example/admin/public-profiles/1', $this->at($included, 'public-profiles:1', 'links', 'self', 'href'));
    }

    #[Test]
    public function theRelatedEndpointReadsTheRemoteTypeAsPrimaryData(): void
    {
        $response = $this->get('/admin/users/1/favorites?include=user', self::ADA);
        $document = $this->decode($response);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['1', '2', '3', '4'], $this->linkageIds($document['data'] ?? null));
        self::assertSame(['public-profiles:1'], \array_keys($this->included($document)));
    }

    #[Test]
    public function aPathPastTheReturnHopIsLoadedLikeALocalPath(): void
    {
        // favorites (remote) -> user (a local public-profiles row) -> favorites (remote
        // again): the profile is loaded through its own provider and its relation is read
        // as a level of its own, through the owner, which hides Ada's private favorite from
        // Mallory.
        $asMallory = $this->decode($this->get('/admin/users/1/favorites?include=user.favorites', self::MALLORY));
        $asAda = $this->decode($this->get('/admin/users/1/favorites?include=user.favorites', self::ADA));

        self::assertSame(['1', '2', '3'], $this->linkageIds($this->at($this->included($asMallory), 'public-profiles:1', 'relationships', 'favorites', 'data')));
        self::assertSame(['1', '2', '3', '4'], $this->linkageIds($this->at($this->included($asAda), 'public-profiles:1', 'relationships', 'favorites', 'data')));
        self::assertSame('https://admin.music.example/admin/public-profiles/1', $this->at($this->included($asAda), 'public-profiles:1', 'links', 'self', 'href'));
    }

    #[Test]
    public function aPathPastTheReturnHopIsValidatedBeforeAnyRemoteRead(): void
    {
        $response = $this->get('/admin/users/1/favorites?include=user.bogus', self::ADA);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('INCLUSION_UNRECOGNIZED', $this->at($this->decode($response), 'errors', 0, 'code'));
        self::assertFalse($this->ownerBooted());
    }

    #[Test]
    public function theRelatedEndpointForwardsTheFilterAndSortTheDescriptorVouchesFor(): void
    {
        $this->pin(null, undated: '3');

        $sorted = $this->decode($this->get('/admin/users/1/favorites?sort=-favoritedAt', self::ADA));
        $undated = $this->decode($this->get('/admin/users/1/favorites?filter[dated]=false', self::ADA));

        self::assertSame(['4', '2', '1'], $this->ids($this->at($sorted, 'data')));
        self::assertSame(['3'], $this->ids($this->at($undated, 'data')));
    }

    #[Test]
    public function aFilterOrSortTheDescriptorCannotVouchForIsRefusedBeforeAnyRemoteRead(): void
    {
        $filter = $this->get('/admin/users/1/favorites?filter[bogus]=1', self::ADA);
        $sort = $this->get('/admin/users/1/favorites?sort=bogus', self::ADA);

        self::assertSame(Response::HTTP_BAD_REQUEST, $filter->getStatusCode(), (string) $filter->getContent());
        self::assertSame('FILTERING_UNRECOGNIZED', $this->at($this->decode($filter), 'errors', 0, 'code'));
        self::assertSame(Response::HTTP_BAD_REQUEST, $sort->getStatusCode(), (string) $sort->getContent());
        self::assertSame('SORTING_UNRECOGNIZED', $this->at($this->decode($sort), 'errors', 0, 'code'));
        self::assertFalse($this->ownerBooted());
    }

    #[Test]
    public function aRowTheReadGateHidesPastTheReturnHopLeavesNoTrace(): void
    {
        // Ada pins a favorite of a user who hides their profile.
        $entityManager = $this->entityManager();
        $hidden = new User('hidden@example.com', 'Hidden', preferences: ['hideProfile' => true]);
        $entityManager->persist($hidden);
        $favorite = new Favorite(new \DateTimeImmutable('2024-05-01T09:00:00+00:00'), 'tracks', '1', $hidden);
        $entityManager->persist($favorite);
        $entityManager->flush();
        $this->pin((string) $favorite->id);

        $included = $this->decode($this->get('/admin/users/1?include=pinnedFavorite.user', self::ADA));
        $linkage = $this->decode($this->get('/admin/users/1?include=pinnedFavorite', self::ADA));

        self::assertSame(['favorites:' . $favorite->id], \array_keys($this->included($included)), 'the hidden profile is not included');
        $user = $this->at($this->included($included), 'favorites:' . $favorite->id, 'relationships', 'user');
        self::assertIsArray($user);
        self::assertArrayHasKey('data', $user);
        self::assertNull($user['data'], 'nor does its id show as linkage');
        self::assertNull($this->at($this->included($linkage), 'favorites:' . $favorite->id, 'relationships', 'user', 'data'), 'not even when only linkage renders');
        self::assertSame(['type' => 'public-profiles', 'id' => '1'], $this->at($this->included($this->decode($this->get('/admin/users/1?include=favorites', self::ADA))), 'favorites:1', 'relationships', 'user', 'data'));
    }

    #[Test]
    public function aCursorPageLinksToTheNextWithTheOwnersCursor(): void
    {
        $first = $this->decode($this->get('/admin/users/1/favorites?page[size]=2', self::ADA));
        $next = $this->at($first, 'links', 'next', 'href');
        self::assertIsString($next);
        \parse_str((string) \parse_url($next, \PHP_URL_QUERY), $query);
        $after = $this->at($query, 'page', 'after');
        self::assertIsString($after);

        $second = $this->decode($this->get('/admin/users/1/favorites?page[after]=' . \rawurlencode($after) . '&page[size]=2', self::ADA));

        self::assertSame(['1', '2'], $this->ids($this->at($first, 'data')));
        self::assertSame(['3', '4'], $this->ids($this->at($second, 'data')));
        self::assertNull($this->at($second, 'links', 'next'));
        self::assertIsString($this->at($second, 'links', 'prev', 'href'));
    }

    #[Test]
    public function theOwnerHidesRowsTheForwardedTokenMayNotSee(): void
    {
        $asMallory = $this->decode($this->get('/admin/users/1?include=favorites', self::MALLORY));
        $anonymous = $this->decode($this->get('/admin/users/1?include=favorites'));
        $asAda = $this->decode($this->get('/admin/users/1?include=favorites', self::ADA));

        self::assertSame(['1', '2', '3'], $this->linkageIds($this->at($asMallory, 'data', 'relationships', 'favorites', 'data')));
        self::assertSame(['1', '2', '3'], $this->linkageIds($this->at($anonymous, 'data', 'relationships', 'favorites', 'data')));
        self::assertSame(['1', '2', '3', '4'], $this->linkageIds($this->at($asAda, 'data', 'relationships', 'favorites', 'data')));
    }

    #[Test]
    public function aBoundaryHopTheTokenCannotReadIsRefusedBeforeAnyRemoteRead(): void
    {
        $response = $this->get('/admin/users/1?include=favorites', self::ADA . '#library:write');
        $error = $this->at($this->decode($response), 'errors', 0);
        self::assertIsArray($error);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('INSUFFICIENT_SCOPE', $error['code'] ?? null);
        self::assertSame('favorites', $this->at($error, 'meta', 'include'));
        self::assertFalse($this->ownerBooted(), 'the owner was never asked');

        $granted = $this->get('/admin/users/1?include=favorites', self::ADA . '#favorites:read');
        self::assertSame(Response::HTTP_OK, $granted->getStatusCode(), (string) $granted->getContent());
    }

    #[Test]
    public function admittedLinkageShowsOnlyTheIdsTheOwnerAdmits(): void
    {
        $this->pin('4');

        $asMallory = $this->decode($this->get('/admin/users/1', self::MALLORY));
        $asAda = $this->decode($this->get('/admin/users/1', self::ADA));
        $linkageAsMallory = $this->decode($this->get('/admin/users/1/relationships/pinnedFavorite', self::MALLORY));
        $linkageAsAda = $this->decode($this->get('/admin/users/1/relationships/pinnedFavorite', self::ADA));

        $pinned = $this->at($asMallory, 'data', 'relationships', 'pinnedFavorite');
        self::assertIsArray($pinned);
        self::assertArrayHasKey('data', $pinned);
        self::assertNull($this->at($asMallory, 'data', 'relationships', 'pinnedFavorite', 'data'));
        self::assertSame(['type' => 'favorites', 'id' => '4'], $this->at($asAda, 'data', 'relationships', 'pinnedFavorite', 'data'));
        self::assertArrayHasKey('data', $linkageAsMallory);
        self::assertNull($linkageAsMallory['data']);
        self::assertSame(['type' => 'favorites', 'id' => '4'], $linkageAsAda['data'] ?? null);
        self::assertArrayNotHasKey('included', $asAda, 'linkage alone includes nothing');
    }

    #[Test]
    public function anOwnerThatFailsFailsTheRequestWith502(): void
    {
        $owner = static::getContainer()->get(SwitchableOwner::class);
        self::assertInstanceOf(SwitchableOwner::class, $owner);
        $owner->down = true;

        $response = $this->get('/admin/users/1?include=favorites', self::ADA);
        $error = $this->at($this->decode($response), 'errors', 0);
        self::assertIsArray($error);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('REMOTE_UNAVAILABLE', $error['code'] ?? null);
        self::assertSame(['parameter' => 'include'], $error['source'] ?? null);
        self::assertSame(['include' => 'favorites'], $error['meta'] ?? null);
    }

    private function get(string $path, ?string $authorization = null): Response
    {
        return $this->handle($path, extraServer: $authorization === null ? [] : ['HTTP_AUTHORIZATION' => $authorization]);
    }

    private function pin(?string $favorite, ?string $undated = null): void
    {
        $entityManager = $this->entityManager();
        $ada = $entityManager->find(User::class, 1);
        self::assertInstanceOf(User::class, $ada);
        $ada->pinnedFavoriteId = $favorite;
        if ($undated !== null) {
            $favoriteRow = $entityManager->find(Favorite::class, (int) $undated);
            self::assertInstanceOf(Favorite::class, $favoriteRow);
            $favoriteRow->favoritedAt = null;
        }
        $entityManager->flush();
        $entityManager->clear();
    }

    private function ownerBooted(): bool
    {
        $owner = static::getContainer()->get('music_catalog.catalog_kernel');
        self::assertInstanceOf(KernelInterface::class, $owner);

        try {
            $owner->getContainer();
        } catch (\LogicException) {
            return false;
        }

        return true;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    private function at(mixed $value, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            $value = \is_array($value) ? $value[$key] ?? null : null;
        }

        return $value;
    }

    /**
     * @param array<mixed> $document
     *
     * @return array<string, array<string, mixed>>
     */
    private function included(array $document): array
    {
        $included = [];
        foreach (\is_array($document['included'] ?? null) ? $document['included'] : [] as $resource) {
            if (\is_array($resource)) {
                $included[\sprintf('%s:%s', \is_string($resource['type'] ?? null) ? $resource['type'] : '', \is_string($resource['id'] ?? null) ? $resource['id'] : '')] = $resource;
            }
        }
        \ksort($included);

        return $included;
    }

    /**
     * The ids of `$data` in their order.
     *
     * @return list<string>
     */
    private function ids(mixed $data): array
    {
        $ids = [];
        foreach (\is_array($data) ? $data : [] as $resource) {
            if (\is_array($resource) && \is_string($resource['id'] ?? null)) {
                $ids[] = $resource['id'];
            }
        }

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function linkageIds(mixed $data): array
    {
        $ids = [];
        foreach (\is_array($data) ? $data : [] as $identifier) {
            if (\is_array($identifier) && \is_string($identifier['id'] ?? null)) {
                $ids[] = $identifier['id'];
            }
        }
        \sort($ids);

        return $ids;
    }
}
