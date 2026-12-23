<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * A member keyed by a `uuid`, bytes on a platform with no native uuid, whose link rows hold
 * its text.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ir_mix')]
class IrMix
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        public Uuid $id,
        #[ORM\Column]
        public string $title = '',
    ) {}
}
