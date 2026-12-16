<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\LinkBudget;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'lb_cover')]
class LbCover
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id,
        #[ORM\OneToOne(targetEntity: LbBook::class, inversedBy: 'cover')]
        #[ORM\JoinColumn(name: 'book_id', referencedColumnName: 'id', nullable: false)]
        public LbBook $book,
    ) {}
}
