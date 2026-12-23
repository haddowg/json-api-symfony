<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\FieldDefaults;

use haddowg\JsonApiBundle\Event\BeforeCreateEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Records the attributes the before-create hook's request carries.
 */
final class BeforeCreateRecorder
{
    /**
     * @var array<array-key, mixed>
     */
    public static array $attributes = [];

    #[AsEventListener]
    public function __invoke(BeforeCreateEvent $event): void
    {
        self::$attributes = $event->request->getResourceAttributes();
    }
}
