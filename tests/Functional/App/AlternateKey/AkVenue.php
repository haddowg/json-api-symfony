<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use Doctrine\ORM\Mapping as ORM;

/**
 * A venue keyed by an integer and seen through an encoded form of its unique `code`.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ak_venue')]
class AkVenue
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\Column(unique: true)]
        public string $code = '',
        #[ORM\Column]
        public string $name = '',
    ) {}
}
