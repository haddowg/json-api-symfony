<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use Doctrine\ORM\Mapping as ORM;

/**
 * An artist keyed by an integer that albums point at, and seen by clients through its
 * unique `identifier`.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ak_artist')]
class AkArtist
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    /**
     * The in-memory store reads the inverse side as a plain list.
     *
     * @var iterable<AkAlbum>
     */
    #[ORM\OneToMany(targetEntity: AkAlbum::class, mappedBy: 'artist')]
    #[ORM\OrderBy(['id' => 'ASC'])]
    public iterable $albums = [];

    public function __construct(
        #[ORM\Column(length: 36, unique: true)]
        public string $identifier = '',
        #[ORM\Column]
        public string $name = '',
    ) {}
}
