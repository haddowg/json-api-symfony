<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use Doctrine\ORM\Mapping as ORM;

/**
 * A station keyed by an integer and seen through a unique integer `number` from the same
 * range, so a primary key and another station's alternate key can be equal.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ak_station')]
class AkStation
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id = 0,
        #[ORM\Column(unique: true)]
        public int $number = 0,
        #[ORM\Column]
        public string $name = '',
    ) {}
}
