<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\DataProvider\Doctrine\AlternateKey;

use Doctrine\ORM\Mapping as ORM;

/**
 * An entity with a `code` column no unique mapping or index covers, and a `slug` a unique
 * index covers.
 */
#[ORM\Entity]
#[ORM\Table(name: 'loose_key')]
#[ORM\UniqueConstraint(name: 'loose_key_slug', columns: ['slug'])]
class LooseKeyEntity
{
    #[ORM\Id]
    #[ORM\Column]
    public int $id = 0;

    #[ORM\Column]
    public string $code = '';

    #[ORM\Column]
    public string $slug = '';
}
