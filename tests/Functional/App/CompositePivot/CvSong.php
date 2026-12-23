<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CompositePivot;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'cv_song')]
class CvSong
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id,
        #[ORM\Column]
        public string $name,
    ) {}
}
