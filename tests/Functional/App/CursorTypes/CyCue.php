<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes;

use Doctrine\ORM\Mapping as ORM;

/**
 * A track's place in a set.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cy_cue')]
class CyCue
{
    use HoldsValues;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: CySet::class)]
        #[ORM\JoinColumn(nullable: false)]
        public CySet $set,
        #[ORM\ManyToOne(targetEntity: CyTrack::class)]
        #[ORM\JoinColumn(nullable: false)]
        public CyTrack $track,
        ?int $value,
    ) {
        $this->setValues($value);
    }
}
