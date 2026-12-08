<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad;

use Doctrine\ORM\Mapping as ORM;

/**
 * An import whose computed relations read a lazy association (`creator`) or plain id
 * columns the resource turns into references.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cl_import')]
class ClImport
{
    /**
     * @param list<int> $reviewerIds
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'integer')]
        public int $id,
        #[ORM\Column(type: 'string')]
        public string $name,
        #[ORM\ManyToOne(targetEntity: ClUser::class)]
        public ?ClUser $creator,
        #[ORM\Column(type: 'integer')]
        public int $authorId,
        #[ORM\Column(type: 'integer')]
        public int $watcherId,
        #[ORM\Column(type: 'json')]
        public array $reviewerIds,
        #[ORM\Column(type: 'integer')]
        public int $teamId,
        #[ORM\ManyToOne(targetEntity: ClFolder::class)]
        public ?ClFolder $folder,
    ) {}
}
