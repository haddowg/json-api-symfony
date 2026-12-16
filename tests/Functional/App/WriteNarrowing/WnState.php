<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\WriteNarrowing;

enum WnState: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}
