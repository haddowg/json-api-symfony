<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * An owner of link rows. `hidden` keeps it from every reader.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ir_playlist')]
class IrPlaylist
{
    /** @var Collection<int, IrPlaylistItem> */
    #[ORM\OneToMany(targetEntity: IrPlaylistItem::class, mappedBy: 'playlist')]
    #[ORM\OrderBy(['position' => 'ASC'])]
    public Collection $items;

    /** @var Collection<int, IrCrateEntry> */
    #[ORM\OneToMany(targetEntity: IrCrateEntry::class, mappedBy: 'owner')]
    public Collection $samples;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id = 0,
        #[ORM\Column]
        public string $name = '',
        #[ORM\Column]
        public bool $hidden = false,
        #[ORM\ManyToOne]
        public ?IrClip $leadClip = null,
    ) {
        $this->items = new ArrayCollection();
        $this->samples = new ArrayCollection();
    }
}
