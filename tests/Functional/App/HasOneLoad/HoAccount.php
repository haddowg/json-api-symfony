<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\HasOneLoad;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ho_account')]
class HoAccount
{
    // The inverse side: the profile's row holds the key, so Doctrine can't make a proxy for it.
    #[ORM\OneToOne(targetEntity: HoProfile::class, mappedBy: 'account')]
    public ?HoProfile $profile = null;

    // The owning side: this row holds the key.
    #[ORM\OneToOne(targetEntity: HoSettings::class)]
    #[ORM\JoinColumn(name: 'settings_id', referencedColumnName: 'id', nullable: true)]
    public ?HoSettings $settings = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id,
        #[ORM\Column]
        public string $name = '',
    ) {}
}
