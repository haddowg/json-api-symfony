<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Federation;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;
use haddowg\JsonApiBundle\Operation\Operation;

#[AsJsonApiResource(operations: [Operation::FetchCollection, Operation::FetchOne])]
final class LeadResource extends AbstractResource
{
    public static string $type = 'leads';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            BelongsTo::make('campaign', 'campaigns')->readOnly(),
            BelongsTo::make('invoice', 'invoices')->readOnly(),
            BelongsTo::make('sourceCampaign', 'campaigns')->readOnly(),
            BelongsTo::make('agent', 'agents')->readOnly(),
        ];
    }
}
