<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

/**
 * Reads the SQL a Doctrine list read ran: which statements read a table, and which of
 * that table's columns a statement's select list names.
 */
trait IdsFirstStatements
{
    /**
     * The SELECT statements among `$statements` that read `$table`, in order.
     *
     * @param list<string> $statements
     *
     * @return list<string>
     */
    private function selectsFrom(array $statements, string $table): array
    {
        return \array_values(\array_filter(
            $statements,
            static fn(string $sql): bool => \str_starts_with(\strtolower(\ltrim($sql)), 'select')
                && \preg_match('/\bFROM ' . \preg_quote($table, '/') . '\s+\w/i', $sql) === 1,
        ));
    }

    /**
     * The columns of `$table` the outermost select list of `$sql` names, sorted.
     *
     * @return list<string>
     */
    private function selectedColumns(string $sql, string $table): array
    {
        $alias = \preg_match('/\bFROM ' . \preg_quote($table, '/') . '\s+(\w+)/i', $sql, $match) === 1 ? $match[1] : null;
        self::assertIsString($alias, $sql);
        $select = \substr($sql, 0, (int) \stripos($sql, ' FROM '));
        \preg_match_all('/\b' . \preg_quote($alias, '/') . '\.(\w+)/', $select, $columns);
        $names = \array_values(\array_unique($columns[1]));
        \sort($names);

        return $names;
    }

    /**
     * The innermost derived table of `$sql`, as a statement of its own.
     */
    private function innermost(string $sql): string
    {
        $start = \strrpos($sql, 'FROM (SELECT ');

        return $start === false ? $sql : \substr($sql, $start + 6);
    }
}
