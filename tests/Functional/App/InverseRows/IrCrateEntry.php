<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use Doctrine\ORM\Mapping as ORM;

/**
 * A link row keyed by its playlist, type and the sample's code, its alternate key.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ir_crate_entry')]
class IrCrateEntry
{
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(inversedBy: 'samples')]
        #[ORM\JoinColumn(name: 'owner_id')]
        public ?IrPlaylist $owner = null,
        #[ORM\Id]
        #[ORM\Column]
        public string $kind = '',
        #[ORM\Id]
        #[ORM\Column]
        public string $code = '',
        #[ORM\Column]
        public int $gain = 0,
    ) {}
}
