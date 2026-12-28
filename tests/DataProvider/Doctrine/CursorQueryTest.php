<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\DataProvider\Doctrine;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApi\Exception\CursorStale;
use haddowg\JsonApiBundle\DataProvider\Doctrine\CursorQuery;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('spec:pagination')]
final class CursorQueryTest extends TestCase
{
    #[Test]
    public function aValueTheDatabaseRefusesMakesTheCursorStale(): void
    {
        $this->expectException(CursorStale::class);
        CursorQuery::run(static fn() => throw self::refused('22P02', 7), $this->reads(...), 'page[before]');
    }

    #[Test]
    public function aDateMySqlRefusesMakesTheCursorStale(): void
    {
        $this->expectException(CursorStale::class);
        CursorQuery::run(static fn() => throw self::refused('HY000', 1525), $this->reads(...), 'page[after]');
    }

    #[Test]
    public function aValueRefusedWithoutTheCursorTooKeepsItsError(): void
    {
        $refused = self::refused('22P02', 7);
        $this->expectExceptionObject($refused);
        CursorQuery::run(static fn() => throw $refused, static fn() => throw self::refused('22P02', 7), 'page[after]');
    }

    #[Test]
    public function anyOtherErrorKeepsItself(): void
    {
        $missing = self::refused('42P01', 7);
        $this->expectExceptionObject($missing);
        CursorQuery::run(static fn() => throw $missing, static fn() => self::fail('The page is not read again.'), 'page[after]');
    }

    private function reads(): QueryBuilder
    {
        $query = $this->createStub(Query::class);
        $query->method('getScalarResult')->willReturn([]);
        $builder = $this->createStub(QueryBuilder::class);
        $builder->method('setMaxResults')->willReturnSelf();
        $builder->method('getQuery')->willReturn($query);

        return $builder;
    }

    private static function refused(string $state, int $code): DriverException
    {
        return new DriverException(new class ('refused', $state, $code) extends AbstractException {}, null);
    }
}
