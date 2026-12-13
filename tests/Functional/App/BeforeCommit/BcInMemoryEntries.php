<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit;

final class BcInMemoryEntries implements BcEntries
{
    public function mainCount(BcParent $parent): int
    {
        $count = 0;
        foreach (BcFactory::entries()->store()->all() as $entry) {
            if ($entry instanceof BcEntry && $entry->parent === $parent && $entry->kind === 'main') {
                ++$count;
            }
        }

        return $count;
    }
}
