<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\IdentifiedMorphMany;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Collection\LinkRows\LinkRowQuery;
use haddowg\JsonApi\Collection\WindowExecutor;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;

/**
 * The options a target may hold, computed the way an application's own query computes
 * them: it filters by `search` on the label and by `advertiser`, the context the options
 * are offered in, sorts by `label`, and pages. The Laravel adapter's twin of this suite
 * holds the same catalog.
 */
final class MtmOptionCatalog
{
    /**
     * Each option: its type, id, label and the advertisers it is offered to.
     */
    public const array OPTIONS = [
        ['agencies', 1, 'Agency One', [42]],
        ['advertisers', 1, 'Northwind Media', [42]],
        ['publishers', 1, 'North Wales Post', []],
        ['agencies', 3, 'Agency Three', []],
        ['advertisers', 2, 'Northern Lights', [42, 7]],
    ];

    /**
     * How many queries the closure ran.
     */
    public static int $queries = 0;

    /**
     * The members each write sent, as `type:id`.
     *
     * @var list<list<string>>
     */
    public static array $writes = [];

    public static function reset(): void
    {
        self::$queries = 0;
        self::$writes = [];
    }

    /**
     * @return CollectionResult<IdentifiedMember>
     */
    public static function page(LinkRowQuery $query): CollectionResult
    {
        ++self::$queries;

        $rows = self::OPTIONS;
        foreach ($query->filters as $directive) {
            $value = \is_scalar($directive->value) ? (string) $directive->value : '';
            $rows = \array_filter($rows, static fn(array $row): bool => match ($directive->key()) {
                'search' => \str_contains(\strtolower($row[2]), \strtolower($value)),
                'advertiser' => \in_array((int) $value, $row[3], true),
                default => true,
            });
        }

        \usort($rows, static function (array $a, array $b) use ($query): int {
            foreach ($query->sorts as $directive) {
                $order = $directive->sort->key() === 'label' ? \strcmp($a[2], $b[2]) : 0;
                if ($order !== 0) {
                    return $directive->descending ? -$order : $order;
                }
            }

            // Ties break by type, then id, so no two pages overlap.
            return [$a[0], $a[1]] <=> [$b[0], $b[1]];
        });

        $members = \array_map(static fn(array $row): IdentifiedMember => IdentifiedMember::of([$row[0], $row[1]], row: ['label' => $row[2]]), $rows);
        $slice = static fn(int $offset, int $limit): array => \array_slice($members, $offset, $limit);

        return (new WindowExecutor())->run($query->window, $query->countable, all: static fn(): array => $members, count: static fn(): int => \count($members), page: $slice, probe: $slice);
    }
}
