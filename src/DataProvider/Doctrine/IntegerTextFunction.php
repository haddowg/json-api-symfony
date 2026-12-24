<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * `JSONAPI_INTEGER(path)`: a text column read as an integer, so an index on an integer
 * column can find the row it names. Text that isn't an integer reads as null or as some
 * integer, so compare the text too.
 *
 * @internal
 */
final class IntegerTextFunction extends FunctionNode
{
    public const string NAME = 'JSONAPI_INTEGER';

    public Node|string $path = '';

    public static function supports(AbstractPlatform $platform): bool
    {
        return $platform instanceof SQLitePlatform || $platform instanceof AbstractMySQLPlatform || $platform instanceof PostgreSQLPlatform;
    }

    public function getSql(SqlWalker $sqlWalker): string
    {
        return self::sql($sqlWalker->getConnection()->getDatabasePlatform(), $this->path instanceof Node ? $this->path->dispatch($sqlWalker) : $this->path);
    }

    public static function sql(AbstractPlatform $platform, string $path): string
    {
        return match (true) {
            $platform instanceof AbstractMySQLPlatform => \sprintf('CAST(%s AS SIGNED)', $path),
            // PostgreSQL refuses the cast of any other text.
            $platform instanceof PostgreSQLPlatform => \sprintf("CASE WHEN %1\$s ~ '^-?[0-9]{1,18}\$' THEN CAST(%1\$s AS BIGINT) END", $path),
            default => \sprintf('CAST(%s AS INTEGER)', $path),
        };
    }

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $this->path = $parser->ArithmeticPrimary();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }
}
