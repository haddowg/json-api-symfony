<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use Doctrine\ORM\Mapping as ORM;

/**
 * A link row: a playlist and the stored type and key of what it holds.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ir_playlist_item')]
class IrPlaylistItem
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id = 0,
        #[ORM\ManyToOne(inversedBy: 'items')]
        #[ORM\JoinColumn(name: 'playlist_id', nullable: true)]
        public ?IrPlaylist $playlist = null,
        #[ORM\Column]
        public string $itemType = '',
        #[ORM\Column]
        public string $itemId = '',
        #[ORM\Column]
        public int $position = 0,
        #[ORM\Column(nullable: true)]
        public ?\DateTimeImmutable $addedAt = null,
        #[ORM\Column(nullable: true)]
        public ?string $note = null,
        #[ORM\ManyToOne]
        public ?IrCurator $addedBy = null,
    ) {}
}
