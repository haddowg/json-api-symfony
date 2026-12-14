<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\IdentifiedMorphMany;

use Doctrine\ORM\PersistentCollection;
use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\MorphToManyBuilder;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\WhereMorph;
use haddowg\JsonApiBundle\Hook\HookContext;
use haddowg\JsonApiBundle\Hook\ResourceLifecycleHooksInterface;
use haddowg\JsonApiBundle\Hook\ResourceLifecycleHooksTrait;

/**
 * The users with `companies` declared by the link rows' fields and written by
 * fillUsing(), so the rows drive reads and the hook every write. `rankedCompanies` reads
 * the same rows by position. The before-update hook records the link rows as loaded and
 * as the hook left them.
 */
final class HookedRowsMtmUserResource extends MtmUserResource implements ResourceLifecycleHooksInterface
{
    use ResourceLifecycleHooksTrait;

    /**
     * Each fill hook call, as the relation, the mode it was handed and the sent `type:id` keys.
     *
     * @var list<array{0: string, 1: ?Mode, 2: list<string>}>
     */
    public static array $fills = [];

    /**
     * The link rows a before-update hook saw: the collection's loaded snapshot, `null` when
     * it is no Doctrine collection, and its current members, each as `type:id`.
     *
     * @var list<array{snapshot: ?list<string>, current: list<string>}>
     */
    public static array $updates = [];

    public static function reset(): void
    {
        self::$fills = [];
        self::$updates = [];
    }

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            $this->companies(),
            MorphToMany::make('rankedCompanies', ['agencies', 'advertisers', 'publishers'])
                ->storedAs('userCompanies')
                ->through(MtmUserCompany::class)
                ->identifiedByRows(owner: 'user', type: 'companyType', id: 'companyId')
                ->fields(Integer::make('position')->hidden())
                ->positionedBy('position')
                ->fillUsing(static fn(mixed $user, mixed $linkage, array $data): mixed => self::recorded('rankedCompanies', $user, $linkage, $data)),
        ];
    }

    public function filters(): array
    {
        return [WhereMorph::make('company', 'userCompanies')];
    }

    protected function companies(): MorphToManyBuilder
    {
        return MorphToMany::make('companies', ['agencies', 'advertisers', 'publishers'])
            ->countable()
            ->storedAs('userCompanies')
            ->through(MtmUserCompany::class)
            // `agency` is a legacy stored value the hook never writes; it still reads as an agency.
            ->identifiedByRows(owner: 'user', type: 'companyType', id: 'companyId', typeMap: [
                'agencies' => 'agencies',
                'agency' => 'agencies',
                'advertisers' => 'advertisers',
                'publishers' => 'publishers',
            ])
            ->fillUsing(static fn(mixed $user, mixed $linkage, array $data): mixed => self::recorded('companies', $user, $linkage, $data));
    }

    public function beforeUpdate(object $entity, object $original, HookContext $context): void
    {
        \assert($entity instanceof MtmUser);
        $rows = $entity->userCompanies;
        self::$updates[] = [
            'snapshot' => $rows instanceof PersistentCollection
                ? \array_values(\array_map(static fn(mixed $row): string => $row instanceof MtmUserCompany ? $row->key() : '', $rows->getSnapshot()))
                : null,
            'current' => $entity->companyKeys(),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function recorded(string $relation, mixed $user, mixed $linkage, array $data): mixed
    {
        \assert($linkage instanceof ToManyRelationship);
        $mode = $data['mode'] ?? null;
        self::$fills[] = [
            $relation,
            $mode instanceof Mode ? $mode : null,
            \array_values(\array_map(static fn($identifier): string => $identifier->type . ':' . $identifier->id, $linkage->resourceIdentifiers)),
        ];

        return self::writeCompanies($user, $linkage, $data);
    }
}
