<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\NullSort;

use Doctrine\ORM\Mapping as ORM;

/**
 * A chart of songs, some of them unranked, and its entries holding a position or none.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ns_chart')]
class NsChart
{
    /**
     * The in-memory store reads the inverse side and the entries as plain lists.
     *
     * @var iterable<NsSong>
     */
    #[ORM\OneToMany(targetEntity: NsSong::class, mappedBy: 'chart')]
    public iterable $songs = [];

    /**
     * @var list<NsSong>
     */
    public array $entries = [];

    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public string $id = '',
        #[ORM\Column]
        public string $name = '',
    ) {}
}
