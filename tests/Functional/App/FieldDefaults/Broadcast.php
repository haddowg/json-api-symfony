<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\FieldDefaults;

final class Broadcast
{
    public ?string $id = null;

    public ?string $label = null;

    public ?bool $public = null;

    public ?\DateTimeImmutable $opens_on = null;

    public ?\DateTimeImmutable $closes_on = null;

    public ?\DateTimeImmutable $embargoed_at = null;
}
