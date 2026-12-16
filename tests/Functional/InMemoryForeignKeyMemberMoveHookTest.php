<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\MemberMove\MemberMoveInMemoryTestKernel;
use PHPUnit\Framework\Attributes\Test;

final class InMemoryForeignKeyMemberMoveHookTest extends ForeignKeyMemberMoveHookConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return MemberMoveInMemoryTestKernel::class;
    }

    protected function afterBoot(): void
    {
        parent::afterBoot();
        MemberMoveInMemoryTestKernel::reset();
    }

    #[Test]
    public function aToOneThePersisterReportsMovesFiresForTheMemberItTakes(): void
    {
        $first = $this->squad(['captain' => ['data' => $this->member('2')]]);
        $second = $this->squad([]);

        $response = $this->handle('/fk-squads/' . $second . '/relationships/captain', 'PATCH', ['data' => $this->member('2')]);
        self::assertContains($response->getStatusCode(), [200, 204], (string) $response->getContent());

        $moves = $this->moves();
        self::assertCount(2, $moves);
        // The create took a member no squad held, the replace one the first squad held.
        self::assertNull($moves[0]->from);
        self::assertSame('captain', $moves[1]->relation->name());
        self::assertSame('2', $this->idOf($moves[1]->member));
        self::assertNotNull($moves[1]->from);
        self::assertSame($first, $this->idOf($moves[1]->from));
        self::assertSame('fk-squads', $moves[1]->fromType);
    }

    #[Test]
    public function aListenerRefusesAToOneThePersisterReportsMovesFor(): void
    {
        $squad = $this->squad([]);

        $response = $this->handle('/fk-squads/' . $squad . '/relationships/captain', 'PATCH', ['data' => $this->member('1')]);
        self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());

        $response = $this->handle('/fk-squads/' . $squad, 'PATCH', ['data' => ['type' => 'fk-squads', 'id' => $squad, 'relationships' => ['captain' => ['data' => $this->member('1')]]]]);
        self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());

        $captain = $this->decode($this->handle('/fk-squads/' . $squad . '/relationships/captain'));
        self::assertArrayHasKey('data', $captain);
        self::assertNull($captain['data']);
    }

    /**
     * @param array<string, mixed> $relationships
     */
    private function squad(array $relationships): string
    {
        $data = ['type' => 'fk-squads', 'attributes' => ['name' => 'Green']];
        if ($relationships !== []) {
            $data['relationships'] = $relationships;
        }
        $response = $this->handle('/fk-squads', 'POST', ['data' => $data]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $created = $this->decode($response)['data'] ?? null;
        self::assertIsArray($created);
        self::assertIsString($created['id'] ?? null);

        return $created['id'];
    }
}
