<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use Doctrine\ORM\Mapping as ORM;

/**
 * A play of an artist, an album or a label, kept as a stored type and the subject's
 * primary key, and the album it was played from.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ak_play')]
class AkPlay
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id = 0,
        #[ORM\Column(nullable: true)]
        public ?string $subjectType = null,
        #[ORM\Column(nullable: true)]
        public ?string $subjectId = null,
        #[ORM\ManyToOne(targetEntity: AkAlbum::class)]
        public ?AkAlbum $album = null,
    ) {}
}
