<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CompositePivot;

use Doctrine\ORM\Mapping as ORM;

/**
 * A song played in a mix by a host on a deck, keyed by all four, so a row is picked by the
 * host's id and then by the deck.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cv_take')]
class CvTake
{
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: CvMix::class)]
        #[ORM\JoinColumn(nullable: false)]
        public CvMix $mix,
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: CvSong::class)]
        #[ORM\JoinColumn(nullable: false)]
        public CvSong $song,
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: CvHost::class)]
        #[ORM\JoinColumn(nullable: false)]
        public CvHost $host,
        #[ORM\Id]
        #[ORM\Column]
        public int $deck,
        #[ORM\Column]
        public string $note,
    ) {}
}
