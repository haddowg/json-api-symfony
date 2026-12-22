<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\Mapping as ORM;

/**
 * An album keyed by an integer, seen through its unique `identifier`, whose artist and
 * label are foreign keys to their primary keys.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ak_album')]
class AkAlbum
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    /**
     * @var iterable<AkArtist>
     */
    #[ORM\ManyToMany(targetEntity: AkArtist::class)]
    #[ORM\JoinTable(name: 'ak_album_feature')]
    #[ORM\OrderBy(['id' => 'ASC'])]
    public iterable $features;

    /**
     * The credited artists as the in-memory store reads them; Doctrine reads them through
     * {@see AkCredit}.
     *
     * @var list<AkArtist>
     */
    public array $credited = [];

    public function __construct(
        #[ORM\Column(length: 36, unique: true)]
        public string $identifier = '',
        #[ORM\Column]
        public string $title = '',
        #[ORM\ManyToOne(targetEntity: AkArtist::class, inversedBy: 'albums')]
        public ?AkArtist $artist = null,
        #[ORM\ManyToOne(targetEntity: AkLabel::class)]
        public ?AkLabel $label = null,
    ) {
        $this->features = new ArrayCollection();
    }
}
