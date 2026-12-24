<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CompositePivot;

use Doctrine\ORM\Mapping as ORM;

/**
 * A song's place in a mix, keyed by the mix, the song and the position, so no single id
 * picks one row of a song a mix plays twice.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cv_cue')]
class CvCue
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
        #[ORM\Column]
        public int $position,
    ) {}
}
