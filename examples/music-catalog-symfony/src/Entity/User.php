<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Examples\MusicCatalog\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use haddowg\JsonApi\Remote\RemoteResourceObject;

/**
 * A user — the Doctrine-mapped twin of core's in-memory
 * {@see https://github.com/haddowg/json-api/blob/main/examples/music-catalog/src/Domain/User.php User}.
 *
 * `email` is unique (the resource attaches a `UniqueEntity` rule, which queries
 * this repository through `symfony/doctrine-bridge`); `preferences` is a JSON
 * column behind an `ArrayHash`; `password`/`passwordConfirm` are write-only on the
 * resource. The `library` OneToOne is the owning side carrying the FK.
 *
 * The id is a database-assigned auto-increment integer (the store-provided default).
 * Not `final` so Doctrine may proxy it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
class User
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[ORM\Column]
    public ?int $id = null;

    /**
     * The inverse side of the playlist→owner association: a user's playlists,
     * mapped by {@see Playlist}'s owning `owner` reference.
     *
     * @var Collection<int, Playlist>
     */
    #[ORM\OneToMany(targetEntity: Playlist::class, mappedBy: 'owner')]
    public Collection $playlists;

    #[ORM\Column(unique: true)]
    public string $email = '';

    #[ORM\Column(name: 'display_name')]
    public string $displayName = '';

    #[ORM\Column(name: 'birth_date', type: 'date_immutable', nullable: true)]
    public ?\DateTimeImmutable $birthDate = null;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json')]
    public array $preferences = [];

    #[ORM\Column(name: 'last_seen_ip', nullable: true)]
    public ?string $lastSeenIp = null;

    #[ORM\Column(nullable: true)]
    public ?string $password = null;

    // The owning side of the user↔library OneToOne (the FK lives here).
    #[ORM\OneToOne(targetEntity: Library::class, inversedBy: 'owner')]
    #[ORM\JoinColumn(name: 'library_id', referencedColumnName: 'id', nullable: true)]
    public ?Library $library = null;

    /**
     * The id of the favorite the user pinned. Favorites live on the default server, and
     * the admin server reads them from it as a remote type, so this is a plain column,
     * not an association.
     */
    #[ORM\Column(name: 'pinned_favorite_id', nullable: true)]
    public ?string $pinnedFavoriteId = null;

    /**
     * @param array<string, mixed> $preferences
     */
    public function __construct(
        string $email = '',
        string $displayName = '',
        ?\DateTimeImmutable $birthDate = null,
        array $preferences = [],
        ?string $lastSeenIp = null,
        ?string $password = null,
        ?Library $library = null,
    ) {
        $this->email = $email;
        $this->displayName = $displayName;
        $this->birthDate = $birthDate;
        $this->preferences = $preferences;
        $this->lastSeenIp = $lastSeenIp;
        $this->password = $password;
        $this->library = $library;
        $this->playlists = new ArrayCollection();
    }

    /**
     * The pinned favorite as the admin server's `pinnedFavorite` relation reads it: an
     * identifier the remote provider loads from the favorites' owner.
     */
    public function getPinnedFavorite(): ?RemoteResourceObject
    {
        return $this->pinnedFavoriteId === null ? null : RemoteResourceObject::identifier('favorites', $this->pinnedFavoriteId);
    }
}
