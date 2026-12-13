<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit;

use Doctrine\ORM\Mapping as ORM;

/**
 * An entry of a {@see BcParent}, `main` or `side`.
 */
#[ORM\Entity]
#[ORM\Table(name: 'bc_entry')]
class BcEntry
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\Column]
    public string $kind = 'side';

    #[ORM\Column]
    public string $label = '';

    #[ORM\ManyToOne(targetEntity: BcParent::class)]
    #[ORM\JoinColumn(nullable: true)]
    public ?BcParent $parent = null;
}
