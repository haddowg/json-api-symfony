<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ir_track')]
class IrTrack
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id = 0,
        #[ORM\Column]
        public string $title = '',
        #[ORM\ManyToOne(inversedBy: 'tracks')]
        public ?IrAlbum $album = null,
    ) {}
}
