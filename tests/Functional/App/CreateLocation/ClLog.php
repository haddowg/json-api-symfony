<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CreateLocation;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'cl_log')]
class ClLog
{
    public function __construct(
        #[ORM\Id]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        #[ORM\Column(type: 'string')]
        public string $id = '',
        #[ORM\Column(type: 'string')]
        public string $name = '',
        #[ORM\ManyToOne(targetEntity: ClNote::class, inversedBy: 'logs')]
        public ?ClNote $note = null,
    ) {}
}
