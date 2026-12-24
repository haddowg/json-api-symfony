<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

/**
 * A member no Doctrine entity maps, of a type with no resource.
 */
final class IrShow
{
    public function __construct(public int $id, public string $title) {}
}
