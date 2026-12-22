<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use Doctrine\ORM\Mapping as ORM;

/**
 * A review of an artist, pointing at it through a plain foreign key field: its primary
 * key in Doctrine, its rendered id in memory.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ak_review')]
class AkReview
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id = 0,
        #[ORM\Column]
        public string $body = '',
        #[ORM\Column(type: 'string', nullable: true)]
        public int|string|null $artistId = null,
    ) {}
}
