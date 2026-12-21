<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * A playlist of artists and albums, each entry a link row holding its stored type and
 * primary key.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ak_playlist')]
class AkPlaylist
{
    /**
     * @var Collection<int, AkPlaylistEntry>
     */
    #[ORM\OneToMany(targetEntity: AkPlaylistEntry::class, mappedBy: 'playlist', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['id' => 'ASC'])]
    public Collection $entries;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id = 0,
        #[ORM\Column]
        public string $name = '',
    ) {
        $this->entries = new ArrayCollection();
    }
}
