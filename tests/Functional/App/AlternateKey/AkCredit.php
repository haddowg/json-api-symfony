<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use Doctrine\ORM\Mapping as ORM;

/**
 * The association entity behind an album's `credited` artists, carrying the artist's role,
 * since when, and a weight.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ak_credit')]
class AkCredit
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: AkAlbum::class)]
        #[ORM\JoinColumn(nullable: false)]
        public AkAlbum $album,
        #[ORM\ManyToOne(targetEntity: AkArtist::class)]
        #[ORM\JoinColumn(nullable: false)]
        public AkArtist $artist,
        #[ORM\Column]
        public string $role = '',
        #[ORM\Column(nullable: true)]
        public ?\DateTimeImmutable $since = null,
        #[ORM\Column]
        public int $weight = 0,
    ) {}
}
