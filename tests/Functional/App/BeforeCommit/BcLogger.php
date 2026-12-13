<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit;

use Psr\Log\AbstractLogger;

/**
 * Keeps what the kernel logs, rather than printing it.
 */
final class BcLogger extends AbstractLogger
{
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        BcScenario::$logged[] = (string) $message;
    }
}
