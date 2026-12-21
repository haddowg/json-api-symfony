<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * A tape keyed by an integer and seen through a unique Symfony `uuid` column.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ak_tape')]
class AkTape
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id = 0,
        #[ORM\Column(type: 'uuid', unique: true)]
        public ?Uuid $identifier = null,
        #[ORM\Column]
        public string $label = '',
    ) {}
}
