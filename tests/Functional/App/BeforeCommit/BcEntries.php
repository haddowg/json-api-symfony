<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit;

/**
 * Reads a parent's entries from storage, as a before-commit check does.
 */
interface BcEntries
{
    public function mainCount(BcParent $parent): int;
}
