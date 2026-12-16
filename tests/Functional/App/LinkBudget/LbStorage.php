<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\LinkBudget;

use Doctrine\ORM\Mapping as ORM;

/**
 * The root of a single-table hierarchy, so a link row points at one of its subclasses.
 */
#[ORM\Entity]
#[ORM\Table(name: 'lb_storage')]
#[ORM\InheritanceType('SINGLE_TABLE')]
#[ORM\DiscriminatorColumn(name: 'kind', type: 'string')]
#[ORM\DiscriminatorMap(['shelf' => LbShelf::class, 'crate' => LbCrate::class])]
abstract class LbStorage
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id,
        #[ORM\Column]
        public string $name = '',
    ) {}
}
