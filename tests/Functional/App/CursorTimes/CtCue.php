<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTimes;

use Doctrine\ORM\Mapping as ORM;

/**
 * A track's place in a set, holding when it plays.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ct_cue')]
class CtCue
{
    use HoldsTimes;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: CtSet::class)]
        #[ORM\JoinColumn(nullable: false)]
        public CtSet $set,
        #[ORM\ManyToOne(targetEntity: CtTrack::class)]
        #[ORM\JoinColumn(nullable: false)]
        public CtTrack $track,
        ?string $at,
    ) {
        $this->setTimes($at);
    }
}
