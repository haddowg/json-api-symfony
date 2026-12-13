<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit;

use Doctrine\ORM\Mapping as ORM;

/**
 * A parent that must hold exactly one `main` entry. One class serves both kernels.
 */
#[ORM\Entity]
#[ORM\Table(name: 'bc_parent')]
class BcParent
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\Column]
    public string $name = '';
}
