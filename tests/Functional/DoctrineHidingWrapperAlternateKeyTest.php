<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey\AkFixtures;
use haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey\AkHidingWrappedKernel;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A provider wrapping the Doctrine one for `ak-artists` and hiding an artist Doctrine
 * would serve: the Doctrine provider only maps the stored primary keys to wire ids, and the
 * wrapper still decides which artists exist, in stored-pair linkage, includes, `WhereMorph`
 * filters and link-row writes.
 */
#[Group('spec:crud')]
final class DoctrineHidingWrapperAlternateKeyTest extends JsonApiFunctionalTestCase
{
    use SeedsAlternateKeys;

    protected static function getKernelClass(): string
    {
        return AkHidingWrappedKernel::class;
    }

    #[Test]
    public function aStoredPairNoRowHoldsIsAServerErrorAndAHiddenOneIsNot(): void
    {
        $this->assertDanglingPairsAreServerErrors();
    }

    #[Test]
    public function aPairTheWrapperHidesRendersNothing(): void
    {
        self::assertSame(404, $this->handle('/ak-artists/' . AkFixtures::HIDDEN)->getStatusCode());

        $plays = $this->rows('/ak-plays?filter[id]=1,4');
        self::assertSame(['type' => 'ak-artists', 'id' => AkFixtures::ADA], $this->linkage($plays['1'] ?? [], 'subject'));
        self::assertNull($this->linkage($plays['4'] ?? [], 'subject'));
        self::assertNull($this->linkage($this->rows('/ak-pins')['4'] ?? [], 'item'));
    }

    #[Test]
    public function anIncludeLeavesOutWhatTheWrapperHides(): void
    {
        $included = $this->includedKeys($this->document('/ak-plays?include=subject'));
        self::assertContains('ak-artists:' . AkFixtures::ADA, $included);
        self::assertNotContains('ak-artists:' . AkFixtures::HIDDEN, $included);

        $entries = $this->document('/ak-playlists/1?include=entries');
        self::assertNotContains('ak-artists:' . AkFixtures::HIDDEN, $this->includedKeys($entries));
        $data = $entries['data'] ?? null;
        self::assertIsArray($data);
        self::assertNotContains('ak-artists:' . AkFixtures::HIDDEN, $this->keysOf($this->linkage($data, 'entries')));
    }

    #[Test]
    public function aWhereMorphFilterMatchesNoRowTheWrapperHides(): void
    {
        self::assertSame(['1'], $this->ids('/ak-plays?filter[subject][type]=ak-artists&filter[subject][id]=' . AkFixtures::ADA));
        self::assertSame([], $this->ids('/ak-plays?filter[subject][type]=ak-artists&filter[subject][id]=' . AkFixtures::HIDDEN));
        self::assertNotContains('4', $this->ids('/ak-plays?filter[subject][type]=ak-artists'));
        self::assertNotContains('4', $this->ids('/ak-pins?filter[item][type]=ak-artists'));
        self::assertSame([], $this->ids('/ak-pins?filter[item][type]=ak-artists&filter[item][id]=' . AkFixtures::HIDDEN));

        // Over link rows: playlist 1 links the hidden artist and Bix.
        self::assertSame([], $this->ids('/ak-playlists?filter[entry][type]=ak-artists&filter[entry][id]=' . AkFixtures::HIDDEN));
        self::assertSame(['1'], $this->ids('/ak-playlists?filter[entry][type]=ak-artists&filter[entry][id]=' . AkFixtures::BIX));
    }

    #[Test]
    public function aWhereMorphFilterMatchesNoRowAWrapperHidesOfAPrimaryKeyType(): void
    {
        // Play 3 names the label `One`, which its wrapping provider hides.
        self::assertNull($this->linkage($this->rows('/ak-plays?filter[id]=3')['3'] ?? [], 'subject'));
        self::assertSame([], $this->ids('/ak-plays?filter[subject][type]=ak-labels&filter[subject][id]=l1'));
        self::assertSame([], $this->ids('/ak-plays?filter[subject][type]=ak-labels'));
        self::assertSame(['3'], $this->ids('/ak-pins?filter[item][type]=ak-labels'));
    }

    #[Test]
    public function aLinkRowWriteCannotNameARowTheWrapperHides(): void
    {
        $response = $this->handle('/ak-playlists/2/relationships/entries', 'PATCH', ['data' => [['type' => 'ak-artists', 'id' => AkFixtures::HIDDEN]]]);
        self::assertSame(404, $response->getStatusCode(), (string) $response->getContent());

        $response = $this->handle('/ak-plays/6/relationships/subject', 'PATCH', ['data' => ['type' => 'ak-artists', 'id' => AkFixtures::HIDDEN]]);
        self::assertSame(404, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * @return array<string, mixed>
     */
    private function document(string $path): array
    {
        $response = $this->handle($path);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());

        return $this->decode($response);
    }

    /**
     * @return list<string>
     */
    private function ids(string $path): array
    {
        $data = $this->document($path)['data'] ?? null;
        self::assertIsArray($data);

        return \array_values(\array_map(static fn(mixed $row): string => \is_array($row) && \is_string($row['id'] ?? null) ? $row['id'] : '', $data));
    }

    /**
     * @return array<string, array<mixed, mixed>>
     */
    private function rows(string $path): array
    {
        $rows = [];
        $data = $this->document($path)['data'] ?? null;
        foreach (\is_array($data) ? $data : [] as $row) {
            $id = \is_array($row) ? $row['id'] ?? null : null;
            if (\is_array($row) && \is_string($id)) {
                $rows[$id] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param array<mixed> $resource
     */
    private function linkage(array $resource, string $relation): mixed
    {
        $relationships = $resource['relationships'] ?? null;
        self::assertIsArray($relationships);
        $relationship = $relationships[$relation] ?? null;
        self::assertIsArray($relationship);

        return $relationship['data'] ?? null;
    }

    /**
     * @return list<string>
     */
    private function keysOf(mixed $identifiers): array
    {
        $keys = [];
        foreach (\is_array($identifiers) ? $identifiers : [] as $identifier) {
            if (\is_array($identifier)) {
                $keys[] = \sprintf('%s:%s', \is_string($identifier['type'] ?? null) ? $identifier['type'] : '', \is_string($identifier['id'] ?? null) ? $identifier['id'] : '');
            }
        }

        return $keys;
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    private function includedKeys(array $document): array
    {
        return $this->keysOf($document['included'] ?? null);
    }
}
