<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseEncoded;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ie_reel')]
class IeReel
{
    /** @var Collection<int, IeClip> */
    #[ORM\OneToMany(targetEntity: IeClip::class, mappedBy: 'reel')]
    public Collection $clips;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id,
        #[ORM\Column]
        public string $name,
    ) {
        $this->clips = new ArrayCollection();
    }
}
