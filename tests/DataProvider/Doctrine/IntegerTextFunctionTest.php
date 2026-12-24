<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\DataProvider\Doctrine;

use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use haddowg\JsonApiBundle\DataProvider\Doctrine\IntegerTextFunction;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(IntegerTextFunction::class)]
final class IntegerTextFunctionTest extends TestCase
{
    #[Test]
    public function eachPlatformReadsTheTextWithItsOwnCast(): void
    {
        self::assertSame('CAST(r.itemId AS INTEGER)', IntegerTextFunction::sql(new SQLitePlatform(), 'r.itemId'));
        self::assertSame('CAST(r.itemId AS SIGNED)', IntegerTextFunction::sql(new MySQLPlatform(), 'r.itemId'));
        self::assertSame("CASE WHEN r.itemId ~ '^-?[0-9]{1,18}$' THEN CAST(r.itemId AS BIGINT) END", IntegerTextFunction::sql(new PostgreSQLPlatform(), 'r.itemId'));
        self::assertFalse(IntegerTextFunction::supports(new OraclePlatform()));
    }
}
