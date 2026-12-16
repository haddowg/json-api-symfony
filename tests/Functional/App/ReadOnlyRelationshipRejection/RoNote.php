<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ReadOnlyRelationshipRejection;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * One class serves both kernels: Doctrine maps it, and the in-memory store holds it as
 * it is.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ro_note')]
class RoNote
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\Column]
    public string $title = '';

    #[ORM\Column]
    public string $author = 'system';

    #[ORM\ManyToOne(targetEntity: self::class)]
    public ?RoNote $partner = null;

    #[ORM\ManyToOne(targetEntity: self::class, inversedBy: 'children')]
    public ?RoNote $parent = null;

    /**
     * @var Collection<int, RoNote>
     */
    #[ORM\OneToMany(targetEntity: self::class, mappedBy: 'parent')]
    public Collection $children;

    public function __construct(string $title = '')
    {
        $this->title = $title;
        $this->children = new ArrayCollection();
    }
}
