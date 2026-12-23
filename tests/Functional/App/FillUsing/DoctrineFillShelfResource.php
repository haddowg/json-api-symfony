<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\FillUsing;

use Doctrine\ORM\EntityManagerInterface;
use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

#[AsJsonApiResource(entity: FillShelf::class)]
final class DoctrineFillShelfResource extends AbstractResource
{
    public static string $type = 'fill-shelves';

    public function __construct(private readonly EntityManagerInterface $entityManager) {}

    public function fields(): array
    {
        return [
            Id::make(),
            HasMany::make('slots', 'fill-slots'),
            // The slots again, read by a query and written by a hook, so neither loads the collection.
            HasMany::make('addedSlots', 'fill-slots')
                ->storedAs('slots')
                ->extractUsing(fn(mixed $shelf): array => $this->entityManager->getRepository(FillSlot::class)->findBy(['shelf' => $shelf], ['id' => 'ASC']))
                ->fillUsing(function (mixed $shelf, mixed $linkage): FillShelf {
                    \assert($shelf instanceof FillShelf && $linkage instanceof ToManyRelationship);
                    foreach ($linkage->resourceIdentifiers as $identifier) {
                        $slot = $this->entityManager->find(FillSlot::class, (string) $identifier->id);
                        \assert($slot instanceof FillSlot);
                        $slot->shelf = $shelf;
                        $shelf->slots->add($slot);
                    }

                    return $shelf;
                }),
        ];
    }
}
