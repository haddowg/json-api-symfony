<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTimes;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ct_track')]
class CtTrack
{
    use HoldsTimes;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id,
        ?string $at,
    ) {
        $this->setTimes($at);
    }
}
