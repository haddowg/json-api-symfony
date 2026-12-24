<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseEncoded;

use Doctrine\ORM\Mapping as ORM;

/**
 * A link row, whose `itemId` may hold a key, a wire id or neither.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ie_mixtape_item')]
class IeMixtapeItem
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id,
        #[ORM\ManyToOne(inversedBy: 'items')]
        #[ORM\JoinColumn(nullable: false)]
        public IeMixtape $mixtape,
        #[ORM\Column]
        public string $itemType,
        #[ORM\Column(nullable: true)]
        public ?string $itemId,
    ) {}
}
