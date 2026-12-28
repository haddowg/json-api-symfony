<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'cy_set')]
class CySet
{
    /** @var Collection<int, CyTrack> */
    #[ORM\OneToMany(targetEntity: CyTrack::class, mappedBy: 'set')]
    public Collection $tracks;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id,
    ) {
        $this->tracks = new ArrayCollection();
    }
}
