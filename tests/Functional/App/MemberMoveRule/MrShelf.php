<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\MemberMoveRule;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * One class serves both kernels: Doctrine maps it, and the in-memory store holds it as it
 * is.
 */
#[ORM\Entity]
#[ORM\Table(name: 'mr_shelf')]
class MrShelf
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[ORM\Column(type: 'integer')]
    public ?int $id = null;

    #[ORM\Column(type: 'string')]
    public string $name = '';

    /**
     * @var Collection<int, MrBook>
     */
    #[ORM\OneToMany(targetEntity: MrBook::class, mappedBy: 'stockShelf')]
    public Collection $stock;

    public function __construct(string $name = '')
    {
        $this->name = $name;
        $this->stock = new ArrayCollection();
    }
}
