<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad;

use Doctrine\ORM\Mapping as ORM;

/**
 * A folder whose owner is a plain id column, read by the resource's closure.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cl_folder')]
class ClFolder
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'integer')]
        public int $id,
        #[ORM\Column(type: 'string')]
        public string $name,
        #[ORM\Column(type: 'integer')]
        public int $ownerId,
    ) {}
}
