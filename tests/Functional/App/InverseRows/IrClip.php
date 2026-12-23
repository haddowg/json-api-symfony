<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use Doctrine\ORM\Mapping as ORM;

/**
 * A member whose wire id is encoded. A link row may hold its key or its wire id.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ir_clip')]
class IrClip
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id = 0,
        #[ORM\Column]
        public string $title = '',
    ) {}
}
