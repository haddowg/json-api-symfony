<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CreateLocation;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\Mapping as ORM;

/**
 * The in-memory store keeps `logs` and `marks` as lists, Doctrine as collections. `marks` is
 * a plain join table.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cl_note')]
class ClNote
{
    /**
     * @var iterable<ClLog>
     */
    #[ORM\OneToMany(targetEntity: ClLog::class, mappedBy: 'note')]
    public iterable $logs;

    /**
     * @var iterable<ClLog>
     */
    #[ORM\ManyToMany(targetEntity: ClLog::class)]
    #[ORM\JoinTable(name: 'cl_note_mark')]
    public iterable $marks;

    public function __construct(
        #[ORM\Id]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        #[ORM\Column(type: 'string')]
        public string $id = '',
        #[ORM\Column(type: 'string')]
        public string $name = '',
    ) {
        $this->logs = new ArrayCollection();
        $this->marks = new ArrayCollection();
    }
}
