<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\HasOneLoad;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ho_profile')]
class HoProfile
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id,
        #[ORM\OneToOne(targetEntity: HoAccount::class, inversedBy: 'profile')]
        #[ORM\JoinColumn(name: 'account_id', referencedColumnName: 'id', nullable: true)]
        public ?HoAccount $account = null,
        #[ORM\Column]
        public string $bio = '',
    ) {}
}
