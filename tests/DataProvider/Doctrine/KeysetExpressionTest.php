<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\DataProvider\Doctrine;

use haddowg\JsonApiBundle\DataProvider\Doctrine\KeysetExpression;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class KeysetExpressionTest extends TestCase
{
    #[Test]
    public function aRepeatableRunsOnlyForThePlacesAQueryWrites(): void
    {
        $suffixes = [];
        $expression = KeysetExpression::repeatable(static function (string $suffix) use (&$suffixes): string {
            $suffixes[] = $suffix;

            return '(SELECT MAX(m' . $suffix . '.score) FROM Member m' . $suffix . ')';
        })->readFromQuery();

        self::assertSame('(SELECT MAX(m_0.score) FROM Member m_0)', $expression->dqlFor(0));
        self::assertSame('(SELECT MAX(m_1.score) FROM Member m_1)', $expression->dqlFor(1));
        self::assertTrue($expression->valueFromQuery);
        self::assertSame(['_0', '_1'], $suffixes);
    }

    #[Test]
    public function aRepeatableBuildsItsUnsuffixedFormOnceWhenRead(): void
    {
        $runs = 0;
        $expression = KeysetExpression::repeatable(static function (string $suffix) use (&$runs): string {
            ++$runs;

            return 'COALESCE(a' . $suffix . '.rank, 0)';
        });

        $first = $expression->dql;
        $second = $expression->dql;

        self::assertSame('COALESCE(a.rank, 0)', $first);
        self::assertSame($first, $second);
        self::assertSame(1, $runs);
    }

    #[Test]
    public function aPlainExpressionReadsAsGiven(): void
    {
        $expression = new KeysetExpression('team.name');

        self::assertSame('team.name', $expression->dql);
        self::assertSame('team.name', $expression->dqlFor(3));
        self::assertFalse($expression->isRepeatable());
    }

    #[Test]
    public function itsDqlCannotBeReassigned(): void
    {
        $expression = new KeysetExpression('team.name');

        $this->expectException(\LogicException::class);
        $expression->dql = 'team.label'; // @phpstan-ignore assign.propertyReadOnly
    }
}
