<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ir_album')]
class IrAlbum
{
    /** @var Collection<int, IrTrack> */
    #[ORM\OneToMany(targetEntity: IrTrack::class, mappedBy: 'album')]
    #[ORM\OrderBy(['id' => 'ASC'])]
    public Collection $tracks;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id = 0,
        #[ORM\Column]
        public string $title = '',
    ) {
        $this->tracks = new ArrayCollection();
    }
}
