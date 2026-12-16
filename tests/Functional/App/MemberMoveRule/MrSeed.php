<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\MemberMoveRule;

/**
 * Shelves 1 "Red" and 2 "Blue". Books 1 "One" and 2 "Two" are on shelf 1, book 3 "Three"
 * is on none and book 4 "Four" is on shelf 2. Shelf 1 also lends, features and stocks
 * book 1.
 */
final class MrSeed
{
    /**
     * @return array{shelves: list<MrShelf>, books: list<MrBook>}
     */
    public static function build(): array
    {
        $shelves = [new MrShelf('Red'), new MrShelf('Blue')];
        $books = [new MrBook('One', $shelves[0]), new MrBook('Two', $shelves[0]), new MrBook('Three'), new MrBook('Four', $shelves[1])];
        $books[0]->borrower = $shelves[0];
        $books[0]->featuredOn = $shelves[0];
        $books[0]->stockShelf = $shelves[0];
        $shelves[0]->stock->add($books[0]);

        return ['shelves' => $shelves, 'books' => $books];
    }
}
