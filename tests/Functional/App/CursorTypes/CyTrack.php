<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Keyed by a uuid, so the tiebreak of every walk is one too.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cy_track')]
class CyTrack
{
    use HoldsValues;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        public Uuid $id,
        #[ORM\ManyToOne(inversedBy: 'tracks')]
        public CySet $set,
        ?int $value,
        #[ORM\ManyToOne(targetEntity: self::class)]
        public ?self $twin = null,
    ) {
        $this->setValues($value);
    }
}
