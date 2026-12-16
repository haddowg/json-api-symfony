<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\HasOneLoad;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasOne;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

/**
 * An account with a `HasOne` on each side of a one-to-one: `profile`, whose key the
 * profile's row holds, and `settings`, whose key the account's own row holds.
 * `shownSettings` is the same association declared `withData()`.
 */
#[AsJsonApiResource(entity: HoAccount::class)]
final class HoAccountResource extends AbstractResource
{
    public static string $type = 'ho-accounts';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            HasOne::make('profile', 'ho-profiles'),
            HasOne::make('settings', 'ho-settings'),
            HasOne::make('shownSettings', 'ho-settings')->storedAs('settings')->withData(),
        ];
    }
}
