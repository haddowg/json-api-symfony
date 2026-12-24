<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseEncoded;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ie_mixtape')]
class IeMixtape
{
    /** @var Collection<int, IeMixtapeItem> */
    #[ORM\OneToMany(targetEntity: IeMixtapeItem::class, mappedBy: 'mixtape')]
    public Collection $items;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id,
        #[ORM\Column]
        public string $name,
        #[ORM\Column]
        public bool $hidden = false,
    ) {
        $this->items = new ArrayCollection();
    }
}
