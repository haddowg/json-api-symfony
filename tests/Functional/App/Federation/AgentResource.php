<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Federation;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;
use haddowg\JsonApiBundle\Operation\Operation;

#[AsJsonApiResource(operations: [Operation::FetchOne])]
final class AgentResource extends AbstractResource
{
    public static string $type = 'agents';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            BelongsTo::make('invoice', 'invoices')->readOnly(),
        ];
    }
}
