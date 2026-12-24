<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

/**
 * An owner no Doctrine entity maps, of a type with no resource.
 */
final class IrCrate
{
    /**
     * @param list<\stdClass> $items its link rows
     */
    public function __construct(public int $id, public string $name, public array $items) {}

    /**
     * @return list<self>
     */
    public static function all(): array
    {
        $row = static fn(int $id, string $key, int $depth): \stdClass => (object) ['id' => $id, 'itemType' => 'track', 'itemId' => $key, 'depth' => $depth];

        return [new self(1, 'Attic', [$row(1, '1', 4), $row(2, '3', 5)]), new self(2, 'Cellar', [$row(3, '1', 6)])];
    }
}
