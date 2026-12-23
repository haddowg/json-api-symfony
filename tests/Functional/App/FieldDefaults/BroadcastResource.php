<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\FieldDefaults;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Constraint\Comparison;
use haddowg\JsonApi\Resource\Field\Boolean;
use haddowg\JsonApi\Resource\Field\Date;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

/**
 * Fields with defaults, two of them only an admin may write. Nothing behind the resource
 * supplies a value of its own, so a stored one came from the request or a `default()`.
 */
#[AsJsonApiResource(server: ['default', 'strict'])]
final class BroadcastResource extends AbstractResource
{
    public static string $type = 'broadcasts';

    public function fields(): array
    {
        $adminOnly = static fn(JsonApiRequestInterface $request): bool => $request->getHeaderLine('X-Role') !== 'admin';

        return [
            Id::make(),
            Str::make('label')->required(),
            Boolean::make('public')->default(false)->readOnly($adminOnly),
            Date::make('opensOn')->storedAs('opens_on')->default('2024-01-01'),
            Date::make('closesOn')->storedAs('closes_on')->nullable()->compareWith('opensOn', Comparison::GreaterThan),
            DateTime::make('embargoedAt')->storedAs('embargoed_at')->default('2024-01-01T12:00:00+05:00')->readOnly($adminOnly),
        ];
    }
}
