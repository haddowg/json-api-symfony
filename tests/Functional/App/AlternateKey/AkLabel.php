<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use Doctrine\ORM\Mapping as ORM;

/**
 * A label whose id is its primary key, beside the alternate-key types.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ak_label')]
class AkLabel
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public string $id = '',
        #[ORM\Column]
        public string $name = '',
    ) {}
}
