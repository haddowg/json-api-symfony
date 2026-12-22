<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ak_playlist_entry')]
class AkPlaylistEntry
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: AkPlaylist::class, inversedBy: 'entries')]
        #[ORM\JoinColumn(nullable: false)]
        public ?AkPlaylist $playlist = null,
        #[ORM\Column]
        public string $entryType = '',
        #[ORM\Column]
        public string $entryId = '',
    ) {}
}
