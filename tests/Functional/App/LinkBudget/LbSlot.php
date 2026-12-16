<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\LinkBudget;

use Doctrine\ORM\Mapping as ORM;

/**
 * The same link as {@see LbPlacement}, identified by a column of its own.
 */
#[ORM\Entity]
#[ORM\Table(name: 'lb_slot')]
class LbSlot
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: LbShelf::class, inversedBy: 'slots')]
        #[ORM\JoinColumn(name: 'shelf_id', referencedColumnName: 'id', nullable: false)]
        public LbShelf $shelf,
        #[ORM\ManyToOne(targetEntity: LbBook::class)]
        #[ORM\JoinColumn(name: 'book_id', referencedColumnName: 'id', nullable: false)]
        public LbBook $book,
        #[ORM\Column]
        public \DateTimeImmutable $createdAt,
    ) {}
}
