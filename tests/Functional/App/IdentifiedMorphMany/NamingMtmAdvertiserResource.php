<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\IdentifiedMorphMany;

use haddowg\JsonApiBundle\Hook\HookContext;
use haddowg\JsonApiBundle\Hook\NamesParentsToValidateInterface;

/**
 * The advertisers, recording each one a write asks for the parents to check before commit.
 */
final class NamingMtmAdvertiserResource extends MtmCompanyResource implements NamesParentsToValidateInterface
{
    public static string $type = 'advertisers';

    /**
     * @var array<int, true> the ids of the advertisers asked, as keys
     */
    public static array $named = [];

    public function parentsToValidate(object $entity, HookContext $context): iterable
    {
        \assert($entity instanceof MtmAdvertiser);
        self::$named[$entity->id] = true;

        return [];
    }
}
