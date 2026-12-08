<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * A folder whose owner is a plain id column, read by the resource's closure, and whose
 * imports are a lazy association a closure returns whole.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cl_folder')]
class ClFolder
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'integer')]
        public int $id,
        #[ORM\Column(type: 'string')]
        public string $name,
        #[ORM\Column(type: 'integer')]
        public int $ownerId,
    ) {
        $this->imports = new ArrayCollection();
    }

    /**
     * @var Collection<int, ClImport>
     */
    #[ORM\OneToMany(targetEntity: ClImport::class, mappedBy: 'folder')]
    public Collection $imports;
}
