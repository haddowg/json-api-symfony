<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\MemberMove;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'fk_squad')]
class Squad
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[ORM\Column(type: 'integer')]
    public ?int $id = null;

    #[ORM\Column(type: 'string')]
    public string $name = '';

    /**
     * Held in memory only, by {@see SquadPersister}.
     */
    public ?object $captain = null;
}
