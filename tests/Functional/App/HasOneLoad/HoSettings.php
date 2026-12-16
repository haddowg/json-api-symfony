<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\HasOneLoad;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ho_settings')]
class HoSettings
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id,
        #[ORM\Column]
        public string $theme = '',
    ) {}
}
