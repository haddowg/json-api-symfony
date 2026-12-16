<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\WriteNarrowing;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * A task whose stored values sit outside what an update may send: the server moved it
 * to `completed`, and the other values were written by a create or by the server.
 */
#[ORM\Entity]
#[ORM\Table(name: 'wn_task')]
class WnTask
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[ORM\Column(type: 'integer')]
    public ?int $id = null;

    #[ORM\Column(type: 'string', enumType: WnState::class)]
    public WnState $state = WnState::Queued;

    #[ORM\Column(type: 'string', nullable: true)]
    public ?string $label = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    public ?int $priority = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    public ?int $ceiling = null;

    #[ORM\Column(type: 'string')]
    public string $note = '';

    #[ORM\Column(type: 'string', nullable: true)]
    public ?string $code = null;

    #[ORM\Column(type: 'string', nullable: true)]
    public ?string $reason = null;

    #[ORM\Column(type: 'string', nullable: true)]
    public ?string $slug = null;

    /**
     * @var list<string>
     */
    #[ORM\Column(type: 'json')]
    public array $tags = [];

    /**
     * @var ?array<string, mixed>
     */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $window = null;

    /**
     * @var ?array<string, mixed>
     */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $step = null;

    /**
     * @var ?array<string, mixed>
     */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $contact = null;

    #[ORM\ManyToOne(targetEntity: self::class)]
    public ?WnTask $parent = null;

    /**
     * @var Collection<int, WnTask>
     */
    #[ORM\ManyToMany(targetEntity: self::class)]
    #[ORM\JoinTable(name: 'wn_task_watcher')]
    public Collection $watchers;

    public function __construct()
    {
        $this->watchers = new ArrayCollection();
    }
}
