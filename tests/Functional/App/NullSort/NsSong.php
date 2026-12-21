<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\NullSort;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ns_song')]
class NsSong
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public string $id = '',
        #[ORM\Column(nullable: true)]
        public ?int $rank = null,
        #[ORM\ManyToOne(targetEntity: NsChart::class, inversedBy: 'songs')]
        public ?NsChart $chart = null,
    ) {}
}
