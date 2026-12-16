<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\MemberMoveRule;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'mr_book')]
class MrBook
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    #[ORM\Column(type: 'integer')]
    public ?int $id = null;

    #[ORM\Column(type: 'string')]
    public string $title = '';

    #[ORM\ManyToOne(targetEntity: MrShelf::class)]
    public ?MrShelf $shelf = null;

    #[ORM\ManyToOne(targetEntity: MrShelf::class)]
    public ?MrShelf $borrower = null;

    #[ORM\ManyToOne(targetEntity: MrShelf::class)]
    public ?MrShelf $featuredOn = null;

    #[ORM\ManyToOne(targetEntity: MrShelf::class, inversedBy: 'stock')]
    public ?MrShelf $stockShelf = null;

    public function __construct(string $title = '', ?MrShelf $shelf = null)
    {
        $this->title = $title;
        $this->shelf = $shelf;
    }
}
