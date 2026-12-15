<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\LinkBudget;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'lb_book')]
class LbBook
{
    /**
     * @var Collection<int, LbReview>
     */
    #[ORM\OneToMany(targetEntity: LbReview::class, mappedBy: 'book')]
    public Collection $reviews;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id,
        #[ORM\Column]
        public string $title,
        #[ORM\ManyToOne(targetEntity: LbPublisher::class)]
        #[ORM\JoinColumn(name: 'publisher_id', referencedColumnName: 'id', nullable: false)]
        public LbPublisher $publisher,
    ) {
        $this->reviews = new ArrayCollection();
    }
}
