<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\LinkBudget;

use Doctrine\ORM\Mapping as ORM;

/**
 * A link row whose id is its two associations: no column of its own identifies it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'lb_placement')]
class LbPlacement
{
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: LbShelf::class, inversedBy: 'placements')]
        #[ORM\JoinColumn(name: 'shelf_id', referencedColumnName: 'id', nullable: false)]
        public LbShelf $shelf,
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: LbBook::class)]
        #[ORM\JoinColumn(name: 'book_id', referencedColumnName: 'id', nullable: false)]
        public LbBook $book,
        #[ORM\Column]
        public \DateTimeImmutable $createdAt,
    ) {}
}
