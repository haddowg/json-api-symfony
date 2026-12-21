<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use Doctrine\ORM\Mapping as ORM;

/**
 * A pin of an artist, an album or a label, kept as a stored type and the item's wire id:
 * the alternate key of an artist or album, the primary key of a label.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ak_pin')]
class AkPin
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id = 0,
        #[ORM\Column(nullable: true)]
        public ?string $itemType = null,
        #[ORM\Column(nullable: true)]
        public ?string $itemId = null,
    ) {}
}
