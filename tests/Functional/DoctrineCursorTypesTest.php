<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApi\Schema\Profile\RelationshipQueriesProfile;
use haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes\CyCue;
use haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes\CySet;
use haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes\CyTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes\CyTrack;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * A cursor walk sorted by a column whose type gives PHP something other than what the column
 * holds visits each row once, in the order one page lists them.
 */
#[Group('spec:pagination')]
final class DoctrineCursorTypesTest extends JsonApiFunctionalTestCase
{
    /** Each track's value, by its number. */
    private const array NUMBERS = [1 => 9, 2 => 10, 3 => null, 4 => 2, 5 => 100, 6 => 10, 7 => 123, 8 => null];

    private const string ID = '0190b6a0-7a3c-7def-8a11-%012d';

    protected static function getKernelClass(): string
    {
        return CyTestKernel::class;
    }

    protected function afterBoot(): void
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());
        $set = new CySet(1);
        $entityManager->persist($set);
        $tracks = [];
        foreach (self::NUMBERS as $number => $value) {
            $track = new CyTrack(Uuid::fromString(\sprintf(self::ID, $number)), $set, $value, $tracks[$number - 1] ?? null);
            $tracks[$number] = $track;
            $entityManager->persist($track);
            $entityManager->persist(new CyCue($set, $track, $value));
        }
        $entityManager->flush();
        $entityManager->clear();
    }

    #[Test]
    public function aWalkVisitsEveryRowOnceInOrder(): void
    {
        $problems = [];
        foreach ($this->sorts() as $path) {
            [$expected] = $this->page($path . '&page[size]=50');
            self::assertCount(8, $expected, $path);
            foreach ([1, 3] as $size) {
                $walked = $this->walk($path . '&page[size]=' . $size);
                if ($walked !== $expected) {
                    $problems[] = \sprintf('%s by %d: %s, not %s', $path, $size, \implode(',', $walked), \implode(',', $expected));
                }
            }
        }

        self::assertSame([], $problems);
    }

    #[Test]
    public function aWalkGoesOnFromAnIncludedFirstPage(): void
    {
        $problems = [];
        foreach (CyTrack::VALUES as $value) {
            foreach (['', '-'] as $direction) {
                foreach (['tracks' => $value, 'cued' => 'cue' . \ucfirst($value)] as $relation => $sort) {
                    $query = \sprintf('relatedQuery[%s][sort]=%s%s', $relation, $direction, $sort);
                    $document = $this->read(\sprintf('/cy-sets/1?include=%s&%s', $relation, $query));
                    $relationship = $this->member($document, 'data', 'relationships', $relation);
                    $walked = $this->ids($relationship);
                    $next = $this->next($relationship);
                    self::assertCount(3, $walked, $query);
                    self::assertNotNull($next, $query);
                    $walked = [...$walked, ...$this->walk($next)];
                    [$expected] = $this->page(\sprintf('/cy-sets/1/%s?sort=%s%s&page[size]=50', $relation, $direction, $sort));
                    if ($walked !== $expected) {
                        $problems[] = \sprintf('%s: %s, not %s', $query, \implode(',', $walked), \implode(',', $expected));
                    }
                }
            }
        }

        self::assertSame([], $problems);
    }

    #[Test]
    public function aCursorCarriesWhatTheColumnHoldsWhereThatDiffers(): void
    {
        $expected = ['rank' => 2, 'number' => 2, 'candidate' => 2, 'grade' => 1, 'price' => 2, 'moment' => 1772355602, 'meta' => '{"rank":100}', 'tags' => 'tag,10'];
        foreach ($expected as $column => $held) {
            self::assertSame("\u{1}" . \json_encode($held), $this->cursor('/cy-tracks?page[size]=1&sort=' . $column)[$column] ?? null, $column);
        }
    }

    #[Test]
    public function aTextTheTypeWouldWriteOtherwiseStillWalks(): void
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->getConnection()->executeStatement("UPDATE cy_track SET v_json = REPLACE(v_json, ':', ' : ')");

        foreach (['', '-'] as $direction) {
            [$expected] = $this->page('/cy-tracks?page[size]=50&sort=' . $direction . 'meta');
            self::assertSame($expected, $this->walk('/cy-tracks?page[size]=1&sort=' . $direction . 'meta'));
        }
    }

    #[Test]
    public function aCursorNeverHoldsADecryptedValue(): void
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $stored = $entityManager->getConnection()->fetchFirstColumn('SELECT v_cy_secret FROM cy_track WHERE v_cy_secret IS NOT NULL ORDER BY v_cy_secret');

        self::assertSame("\u{1}" . \json_encode($stored[0] ?? null), $this->cursor('/cy-tracks?page[size]=1&sort=secret')['secret'] ?? null);
        $sealed = $entityManager->getConnection()->fetchFirstColumn('SELECT v_cy_sealed FROM cy_track WHERE v_cy_sealed IS NOT NULL ORDER BY v_cy_sealed');
        $lowest = \is_resource($sealed[0] ?? null) ? \stream_get_contents($sealed[0]) : $sealed[0] ?? null;
        self::assertIsString($lowest);
        self::assertSame("\u{2}" . \base64_encode($lowest), $this->cursor('/cy-tracks?page[size]=1&sort=sealed')['sealed'] ?? null);
        self::assertStringNotContainsString('secret 1', (string) \json_encode($this->cursor('/cy-tracks?page[size]=2&sort=twinSecret')));
    }

    #[Test]
    public function noCursorHoldsRawBytes(): void
    {
        foreach (['uuid', 'ulid', 'number'] as $value) {
            $cursor = $this->cursor('/cy-tracks?page[size]=2&sort=' . $value);
            foreach (['id', ...($value === 'number' ? [] : [$value])] as $column) {
                self::assertIsString($cursor[$column] ?? null);
                self::assertMatchesRegularExpression('/^[0-9A-Za-z-]{26,36}$/', $cursor[$column]);
            }
        }
    }

    #[Test]
    public function anEarlierCursorPagesOnOrIsStale(): void
    {
        // The value a cursor held before it carried the column's own, after track 2, and
        // whether it still marks that place.
        $held = [
            'price' => [0.1, true],
            'uuid' => [\sprintf(self::ID, 10), true],
            'rank' => [null, false],
            'number' => ['no. 10', false],
            'grade' => ['mid', false],
            'secret' => ['secret 10', false],
            'sealed' => ['sealed 10', false],
            'moment' => ['2026-03-01T09:00:10.000000+00:00', false],
            'meta' => [null, false],
            'tags' => [null, false],
        ];
        foreach ($held as $column => [$value, $reads]) {
            foreach (['', '-'] as $direction) {
                [$all] = $this->page('/cy-tracks?page[size]=50&sort=' . $direction . $column);
                $response = $this->after($direction . $column, $value);
                self::assertSame($reads ? 200 : 400, $response->getStatusCode(), $direction . $column . ': ' . $response->getContent());
                if ($reads) {
                    self::assertSame(\array_slice($all, (int) \array_search('2', $all, true) + 1), $this->ids($this->decode($response)), $direction . $column);
                } else {
                    self::assertStringContainsString('CURSOR_STALE', (string) $response->getContent());
                }
            }
        }
    }

    #[Test]
    public function aNonsenseCursorNeverFails(): void
    {
        foreach (CyTrack::VALUES as $column) {
            foreach ([null, 'nonsense', '', 7, 1.5, '99999999999999999999', true, "a\0b", "\u{1}", "\u{1}[1]", "\u{1}null", "\u{1}\"x\"", "\u{2}*", "\u{2}eA=="] as $value) {
                foreach (['', '-'] as $direction) {
                    $response = $this->after($direction . $column, $value);
                    self::assertContains($response->getStatusCode(), [200, 400], $column . ' ' . \var_export($value, true) . ': ' . $response->getContent());
                }
            }
        }
        foreach ([null, 'nonsense', 7, 1.5, "a\0b"] as $id) {
            $response = $this->after('plays', 7, $id);
            self::assertContains($response->getStatusCode(), [200, 400], \var_export($id, true) . ': ' . $response->getContent());
        }
    }

    /**
     * The page after track 2, whose value under `$sort` a cursor holds as `$value`.
     */
    private function after(string $sort, string|int|float|bool|null $value, string|int|float|null $id = '0190b6a0-7a3c-7def-8a11-000000000002'): Response
    {
        $column = \ltrim($sort, '-');
        $descending = $sort !== $column;
        $token = \rtrim(\strtr(\base64_encode((string) \json_encode([$column => $value, 'id' => $id, '_pointsToNextItems' => true, '_d' => [$column => $descending, 'id' => $descending]])), '+/', '-_'), '=');

        return $this->handle('/cy-tracks?page[size]=50&sort=' . $sort . '&page[after]=' . $token);
    }

    /**
     * @return iterable<string>
     */
    private function sorts(): iterable
    {
        foreach (CyTrack::VALUES as $value) {
            foreach (['', '-'] as $direction) {
                yield '/cy-tracks?sort=' . $direction . $value;
                yield '/cy-tracks?sort=' . $direction . 'twin' . \ucfirst($value);
                yield '/cy-sets/1/tracks?sort=' . $direction . $value;
                yield '/cy-sets/1/cued?sort=' . $direction . 'cue' . \ucfirst($value);
            }
        }
    }

    /**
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

        return [$this->ids($document), $this->next($document)];
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $path): array
    {
        $response = $this->handle($path, extraServer: ['HTTP_ACCEPT' => 'application/vnd.api+json;profile="' . RelationshipQueriesProfile::URI . '"']);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());

        return $this->decode($response);
    }

    /**
     * The keyset values the next page's cursor holds.
     *
     * @return array<array-key, mixed>
     */
    private function cursor(string $path): array
    {
        $next = $this->page($path)[1];
        self::assertNotNull($next);
        \parse_str((string) \parse_url($next, \PHP_URL_QUERY), $query);
        $page = $query['page'] ?? null;
        self::assertIsArray($page);
        self::assertIsString($page['after'] ?? null);
        $cursor = \json_decode((string) \base64_decode(\strtr($page['after'], '-_', '+/'), true), true);
        self::assertIsArray($cursor);

        return $cursor;
    }

    /**
     * The number of each member of `$document`'s data.
     *
     * @param array<array-key, mixed> $document
     *
     * @return list<string>
     */
    private function ids(array $document): array
    {
        self::assertIsArray($document['data'] ?? null);
        $ids = [];
        foreach ($document['data'] as $member) {
            self::assertIsArray($member);
            self::assertIsString($member['id'] ?? null);
            $ids[] = (string) (int) \substr($member['id'], -12);
        }

        return $ids;
    }

    /**
     * @param array<array-key, mixed> $document
     */
    private function next(array $document): ?string
    {
        $links = $document['links'] ?? null;
        $next = \is_array($links) ? $links['next'] ?? null : null;
        $href = \is_array($next) ? $next['href'] ?? null : $next;

        return \is_string($href) ? \str_replace('https://example.test', '', $href) : null;
    }

    /**
     * @param array<array-key, mixed> $document
     *
     * @return array<array-key, mixed>
     */
    private function member(array $document, string ...$path): array
    {
        foreach ($path as $key) {
            $document = $document[$key] ?? null;
            self::assertIsArray($document, $key);
        }

        return $document;
    }
}
