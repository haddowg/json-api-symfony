<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\LinkBudget;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class LbShelf extends LbStorage
{
    /**
     * @var Collection<int, LbPlacement>
     */
    #[ORM\OneToMany(targetEntity: LbPlacement::class, mappedBy: 'shelf')]
    public Collection $placements;

    /**
     * @var Collection<int, LbSlot>
     */
    #[ORM\OneToMany(targetEntity: LbSlot::class, mappedBy: 'shelf')]
    public Collection $slots;

    /**
     * @var Collection<int, LbBook>
     */
    #[ORM\ManyToMany(targetEntity: LbBook::class)]
    #[ORM\JoinTable(name: 'lb_shelf_book')]
    public Collection $plainBooks;

    public function __construct(int $id, string $name = '')
    {
        parent::__construct($id, $name);
        $this->placements = new ArrayCollection();
        $this->slots = new ArrayCollection();
        $this->plainBooks = new ArrayCollection();
    }
}
