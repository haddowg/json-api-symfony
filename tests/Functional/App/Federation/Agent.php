<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Federation;

use haddowg\JsonApi\Remote\RemoteResourceObject;

/**
 * A local agent working leads, holding an invoice the `billing` owner serves.
 */
final class Agent
{
    public function __construct(
        public string $id = '',
        public string $name = '',
        public ?RemoteResourceObject $invoice = null,
    ) {}
}
