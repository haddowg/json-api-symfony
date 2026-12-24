<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use Doctrine\ORM\Mapping as ORM;

/**
 * A member rendered by its code, not its primary key.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ir_sample')]
class IrSample
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id = 0,
        #[ORM\Column(unique: true, nullable: true)]
        public ?string $code = '',
        #[ORM\Column]
        public string $title = '',
    ) {}
}
