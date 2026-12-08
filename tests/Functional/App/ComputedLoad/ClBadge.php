<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad;

use Doctrine\ORM\Mapping as ORM;

/**
 * A badge identified by its user and code together, and exposed by a slug of both.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cl_badge')]
class ClBadge
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'integer')]
        public int $userId,
        #[ORM\Id]
        #[ORM\Column(type: 'string')]
        public string $code,
        #[ORM\Column(type: 'string')]
        public string $label,
        #[ORM\Column(type: 'string')]
        public string $slug = '',
    ) {
        $this->slug = $userId . '-' . $code;
    }
}
