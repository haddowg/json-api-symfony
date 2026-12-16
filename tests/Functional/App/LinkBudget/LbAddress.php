<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\LinkBudget;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'lb_address')]
class LbAddress
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public int $id,
        #[ORM\Column]
        public string $city,
        #[ORM\ManyToOne(targetEntity: LbCountry::class)]
        #[ORM\JoinColumn(name: 'country_id', referencedColumnName: 'id', nullable: false)]
        public LbCountry $country,
    ) {}
}
