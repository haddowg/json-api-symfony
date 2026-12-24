<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use Doctrine\ORM\Mapping as ORM;

/**
 * A member keyed by a uuid kept as text, which its link rows hold in either case.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ir_episode')]
class IrEpisode
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 36)]
        public string $id = '',
        #[ORM\Column]
        public string $title = '',
    ) {}
}
