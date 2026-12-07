<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad;

use Doctrine\ORM\Mapping as ORM;

/**
 * A team the scope hides when `$hidden` is set.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cl_team')]
class ClTeam
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'integer')]
        public int $id,
        #[ORM\Column(type: 'string')]
        public string $name,
        #[ORM\Column(type: 'boolean')]
        public bool $hidden = false,
    ) {}
}
