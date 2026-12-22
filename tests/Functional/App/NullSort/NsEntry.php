<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\NullSort;

use Doctrine\ORM\Mapping as ORM;

/**
 * A chart entry, holding the song's position or none.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ns_entry')]
class NsEntry
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: NsChart::class)]
        #[ORM\JoinColumn(nullable: false)]
        public NsChart $chart,
        #[ORM\ManyToOne(targetEntity: NsSong::class)]
        #[ORM\JoinColumn(nullable: false)]
        public NsSong $song,
        #[ORM\Column(nullable: true)]
        public ?int $position = null,
    ) {}
}
