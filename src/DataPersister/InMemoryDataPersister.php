<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataPersister;

use Doctrine\Common\Collections\Collection;
use haddowg\JsonApi\Collection\LinkRows\InMemoryLinkRows;
use haddowg\JsonApi\Collection\LinkRows\LinkRowWrite;
use haddowg\JsonApi\Collection\LinkRows\LinkRowWritePlan;
use haddowg\JsonApi\Exception\ClientGeneratedIdAlreadyExists;
use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship;
use haddowg\JsonApi\Hydrator\Relationship\ToOneRelationship;
use haddowg\JsonApi\Resource\Field\AbstractFieldValue;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\PivotRelationInterface;
use haddowg\JsonApi\Resource\Field\Positions;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\StoredIdForms;
use haddowg\JsonApi\Schema\ResourceIdentifier;
use haddowg\JsonApiBundle\DataProvider\InMemoryStore;
use haddowg\JsonApiBundle\Validation\RelationshipTypeUnacceptable;

/**
 * The in-memory write witness: it persists through the same {@see InMemoryStore}
 * an {@see \haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider} reads from,
 * so a created, updated, or deleted resource is immediately visible to reads —
 * the write twin of that provider, mirroring how the Doctrine pair shares one
 * `EntityManager`.
 *
 * One instance answers for a single `$type`. A `$factory` produces the blank
 * instance the handler hydrates on create (the store holds no class metadata of
 * its own).
 *
 * For relationship mutations the store holds the related **objects** (not raw
 * ids): so {@see mutateRelationship()} resolves a linkage id back to the stored
 * object through the optional `$relatedResolver` — a `(type, id) → ?object`
 * lookup the kernel wires across the related types' stores — and sets the parent's
 * association property to that object (or list of objects). A persister with no
 * resolver supports only whole-resource writes. `TModel` is the class of the store's
 * rows, so the factory returns one.
 *
 * @template-covariant TModel of object = object
 */
final class InMemoryDataPersister implements DataPersisterInterface, DeclaresWriteRefusalsInterface, DefersRelationshipWritesInterface, TransactionalDataPersisterInterface, WritesLinkRowsInterface, WritesPositionsInterface, WritesPolymorphicForeignKeysInterface
{
    /**
     * The parents a relationship write changed with `$flush = false`, saved by
     * {@see writeDeferred()}, keyed by object id.
     *
     * @var array<int, object>
     */
    private array $held = [];

    /**
     * How many parents were held when each transaction began, innermost last.
     *
     * @var list<int>
     */
    private array $heldAt = [];

    /**
     * @param InMemoryStore<TModel>                    $store           the store shared with the read provider
     * @param \Closure(): TModel                       $factory         builds a fresh, unpopulated instance for create
     * @param (\Closure(string, string): ?object)|null $relatedResolver resolves a related (type, id) to the stored object,
     *                                                                  for relationship mutation; null disables it
     */
    public function __construct(
        private readonly string $type,
        private readonly InMemoryStore $store,
        private readonly \Closure $factory,
        private readonly ?\Closure $relatedResolver = null,
    ) {}

    /**
     * Saves the parents the relationship writes since the last write changed. The store
     * keeps no unique position key, so the rows already hold their final positions.
     */
    public function writeDeferred(): void
    {
        $held = $this->held;
        $this->held = [];
        foreach ($held as $parent) {
            $this->store->save($parent);
        }
    }

    /**
     * The store keeps nothing apart from the models, so a write the handler hands over is
     * made at once, where a hook sees it.
     */
    public function defer(\Closure $write): void
    {
        $write();
    }

    private function hold(object $parent, bool $flush): void
    {
        if ($flush) {
            $this->writeDeferred();
            $this->store->save($parent);

            return;
        }

        $this->held[\spl_object_id($parent)] = $parent;
    }

    public function supports(string $type): bool
    {
        return $type === $this->type;
    }

    /**
     * The store never refuses to detach a member.
     */
    public function canRefuseDetachment(string $type, RelationInterface $relation): bool
    {
        return false;
    }

    /**
     * The persister itself never answers `404` for linkage.
     */
    public function canMissLinkage(string $type, RelationInterface $relation): bool
    {
        return false;
    }

    /**
     * Snapshots the shared store, so the subsequent in-memory writes
     * ({@see create()}/{@see update()}/{@see delete()}/{@see mutateRelationship()})
     * can be discarded by {@see rollback()} or kept by {@see commit()} — the
     * in-memory analogue of opening a database transaction.
     */
    public function beginTransaction(): void
    {
        $this->heldAt[] = \count($this->held);
        $this->store->snapshot();
    }

    /**
     * Keeps every write made since {@see beginTransaction()} (discarding the
     * snapshot), the in-memory analogue of committing.
     */
    public function commit(): void
    {
        if (\count($this->held) > (\array_pop($this->heldAt) ?? 0)) {
            throw new \LogicException('Relationship writes held during the write were never saved: call writeDeferred() before the transaction commits.');
        }
        $this->store->discardSnapshot();
    }

    /**
     * Restores the store to its snapshot, discarding every write made since
     * {@see beginTransaction()} — the in-memory analogue of a rollback.
     */
    public function rollback(): void
    {
        \array_pop($this->heldAt);
        $this->held = [];
        $this->store->restore();
    }

    public function instantiate(string $type): object
    {
        return ($this->factory)();
    }

    public function create(string $type, object $entity): object
    {
        // A server-generated create carries no id yet, so only a client id can collide. A
        // before hook that saved the entity already holds its own id.
        $id = $this->store->idOf($entity);
        $stored = $id !== null ? $this->store->find($id) : null;
        if ($id !== null && $stored !== null && $stored !== $entity) {
            throw new ClientGeneratedIdAlreadyExists($id);
        }

        $this->writeDeferred();
        $this->store->save($entity);

        return $entity;
    }

    public function update(string $type, object $entity): object
    {
        $this->writeDeferred();
        $this->store->save($entity);

        return $entity;
    }

    public function delete(string $type, object $entity): void
    {
        $this->store->remove($entity);
    }

    /**
     * The in-memory store holds no column constraints, so a foreign key may always be cleared.
     */
    public function requiresForeignKey(string $relatedType, ForeignKey $foreignKey): bool
    {
        return false;
    }

    public function writeForeignKey(string $relatedType, ForeignKey $foreignKey, object $parent, mixed $parentKey, array $attach, array $detach, bool $flush = true): void
    {
        if ($foreignKey->morphColumns() !== null) {
            throw new \LogicException(\sprintf('The foreign key "%s" is a MorphTo, which writes two fields and needs the parent\'s type: call writePolymorphicForeignKey().', $foreignKey->name));
        }

        foreach ($detach as $row) {
            Accessor::set($row, $foreignKey->column, null);
            $this->store->save($row);
        }
        foreach ($attach as $row) {
            Accessor::set($row, $foreignKey->column, $foreignKey->isRelation() ? $parent : self::storable($row, $foreignKey->column, $parentKey));
            $this->store->save($row);
        }
    }

    public function writePolymorphicForeignKey(string $relatedType, ForeignKey $foreignKey, string $parentType, mixed $parentKey, array $attach, array $detach, bool $flush = true): void
    {
        $morph = $foreignKey->morphColumns()
            ?? throw new \LogicException(\sprintf('The foreign key "%s" is no MorphTo declared with identifiedByColumns().', $foreignKey->name));
        $stored = $morph->storedValueFor($parentType);
        foreach ($detach as $row) {
            Accessor::set($row, $morph->type, null);
            Accessor::set($row, $morph->id, null);
            $this->store->save($row);
        }
        foreach ($attach as $row) {
            Accessor::set($row, $morph->type, $stored);
            Accessor::set($row, $morph->id, self::storable($row, $morph->id, $parentKey));
            $this->store->save($row);
        }
    }

    /**
     * `$key`, a parent's decoded wire id, in the form `$row`'s typed `$property` holds: an
     * integer from a digit string, a string from an integer, and a value object such as a
     * `Uuid` through its class's `fromString()`, as a database read would hydrate it. A
     * property with no single named type, or a key already of its type, takes the key as is.
     */
    private static function storable(object $row, string $property, mixed $key): mixed
    {
        if ($key === null || !\property_exists($row, $property)) {
            return $key;
        }

        $type = (new \ReflectionProperty($row, $property))->getType();
        if (!$type instanceof \ReflectionNamedType) {
            return $key;
        }

        $name = $type->getName();

        return match (true) {
            $name === 'int' && \is_string($key) && \preg_match('/^-?\d+$/', $key) === 1 => (int) $key,
            $name === 'string' && (\is_int($key) || $key instanceof \Stringable) => (string) $key,
            !$type->isBuiltin() && !$key instanceof $name && (\is_string($key) || $key instanceof \Stringable) && \method_exists($name, 'fromString') => $name::fromString((string) $key),
            default => $key,
        };
    }

    public function mutateRelationship(
        string $type,
        object $entity,
        RelationInterface $relation,
        ToOneRelationship|ToManyRelationship $linkage,
        Mode $mode,
        bool $flush = true,
    ): object {
        $property = $relation->column() ?? $relation->name();

        $columns = $relation instanceof MorphTo ? $relation->identifierColumns() : null;
        if ($linkage instanceof ToOneRelationship && $columns !== null) {
            // A MorphTo identified by columns stores the target's type and key, not the target.
            $identifier = $linkage->resourceIdentifier;
            $type = $identifier?->id !== null ? $this->relatedTypeOf($relation, $identifier) : null;
            $related = $type !== null && $identifier?->id !== null ? $this->resolveRelated($type, $identifier->id) : null;
            Accessor::set($entity, $columns->type, $type === null ? null : $columns->storedValueFor($type));
            Accessor::set($entity, $columns->id, $type === null ? null : self::storable($entity, $columns->id, $related !== null && \property_exists($related, 'id') ? $related->id : $identifier?->id));
        } elseif ($linkage instanceof ToOneRelationship) {
            // Replace (or, when the linkage is empty, clear) the to-one reference.
            $identifier = $linkage->resourceIdentifier;
            $entity->{$property} = $identifier?->id !== null
                ? $this->resolveRelated($this->relatedTypeOf($relation, $identifier), $identifier->id)
                : null;
        } else {
            $members = $this->applyToMany($entity, $property, $relation, $linkage, $mode);
            $held = $entity->{$property} ?? null;
            if ($held instanceof Collection) {
                // Refill the collection the model holds, so a typed property keeps its type.
                $held->clear();
                foreach ($members as $member) {
                    $held->add($member);
                }
            } else {
                $entity->{$property} = $members;
            }
            if ($relation instanceof BelongsToMany) {
                $this->writePivotRows($entity, $relation, $linkage, $members, $mode);
            }
        }

        $this->hold($entity, $flush);

        return $entity;
    }

    /**
     * Mutates a positioned to-many and writes each member's position onto it. A pivot
     * relation's positions live on its pivot rows, which {@see mutateRelationship()} writes.
     */
    public function mutatePositioned(
        string $type,
        object $entity,
        RelationInterface $relation,
        ToManyRelationship $linkage,
        Mode $mode,
        string $column,
        bool $flush = true,
    ): object {
        if ($relation instanceof PivotRelationInterface) {
            return $this->mutateRelationship($type, $entity, $relation, $linkage, $mode, $flush);
        }

        $property = $relation->column() ?? $relation->name();
        $current = PositionTargets::current($this->keyed($this->currentList($entity, $property)), $column);
        $this->mutateRelationship($type, $entity, $relation, $linkage, $mode, false);

        $incoming = [];
        foreach ($linkage->resourceIdentifiers as $identifier) {
            if ($identifier->id !== null) {
                $incoming[] = $identifier->id;
            }
        }

        $this->writePositions($entity, $current, PositionTargets::for($mode, $current, $incoming), $this->keyed($this->currentList($entity, $property)), $column, $flush);

        return $entity;
    }

    /**
     * The store holds no unique position key, so the final positions are written at once.
     */
    public function writePositions(object $parent, array $current, array $target, array $rows, string $column, bool $flush = true): void
    {
        PositionTargets::writeFinal($target, $rows, $column);

        $this->hold($parent, $flush);
    }

    /**
     * @param list<object> $members
     *
     * @return array<string, object>
     */
    private function keyed(array $members): array
    {
        $keyed = [];
        foreach ($members as $member) {
            $keyed[$this->idOf($member)] = $member;
        }

        return $keyed;
    }

    /**
     * Applies a declared `MorphToMany`'s link-row plan to the rows held on the parent
     * through core's {@see InMemoryLinkRows::write()}, which checks no pass puts two rows at
     * one position. A new row's scalar values take the types its class declares, the
     * in-memory store's storage form, and the rows go back into the collection the parent
     * held them in.
     */
    public function writeLinkRows(object $parent, MorphToMany $relation, LinkRowWritePlan $plan, bool $flush = true): object
    {
        $through = $relation->linkRowFields()?->through;
        $inserts = [];
        foreach ($plan->inserts as $insert) {
            $values = [];
            foreach ($insert->values as $field => $value) {
                $values[$field] = $through !== null ? $this->storageValue($through, $field, $value) : $value;
            }
            $inserts[] = new LinkRowWrite($insert->member, $values, $insert->additional, $insert->pivot);
        }

        $written = (new InMemoryLinkRows())->write(
            $relation,
            $parent,
            new LinkRowWritePlan($plan->deletes, $plan->temporary, $plan->updates, $inserts),
            $through !== null && \class_exists($through) ? static fn(): object => self::newRow($through) : null,
            static fn(mixed $held, array $rows): mixed => self::storeRows($relation, $held, $rows),
        );
        $parent = \is_object($written) ? $written : $parent;

        $this->hold($parent, $flush);

        return $parent;
    }

    /**
     * Stores `$rows` back on the parent: refilling the collection it holds them in, so a
     * typed collection property keeps its type, else as a list.
     *
     * @param list<mixed> $rows
     */
    private static function storeRows(MorphToMany $relation, mixed $parent, array $rows): mixed
    {
        $field = $relation->column() ?? $relation->name();
        $held = Accessor::get($parent, $field);
        if (!$held instanceof Collection) {
            return Accessor::set($parent, $field, $rows);
        }

        $held->clear();
        foreach ($rows as $row) {
            $held->add($row);
        }

        return $parent;
    }

    /**
     * A new link row: constructed when its class takes no required argument, else
     * created without its constructor, as Doctrine does, since the plan sets every field
     * the row needs.
     *
     * @param class-string $class
     */
    private static function newRow(string $class): object
    {
        $reflection = new \ReflectionClass($class);
        $constructor = $reflection->getConstructor();

        return $constructor === null || $constructor->getNumberOfRequiredParameters() === 0
            ? $reflection->newInstance()
            : $reflection->newInstanceWithoutConstructor();
    }

    /**
     * `$value` as the scalar type `$class` declares for `$field`, so a key that arrives as
     * a numeric string lands in an `int` property.
     */
    private function storageValue(string $class, string $field, mixed $value): mixed
    {
        if (!\is_string($value) || !\class_exists($class) || !\property_exists($class, $field)) {
            return $value;
        }

        $type = (new \ReflectionProperty($class, $field))->getType();
        $name = $type instanceof \ReflectionNamedType ? $type->getName() : null;

        return match (true) {
            $name === 'int' && \preg_match('/^-?\d+$/', $value) === 1 => (int) $value,
            $name === 'float' && \is_numeric($value) => (float) $value,
            default => $value,
        };
    }

    /**
     * Computes the new to-many object list for `$mode`: replace sets the whole
     * resolved list, add appends the resolved members (idempotent on id), remove
     * subtracts the linkage ids from the current list.
     *
     * @return list<object>
     */
    private function applyToMany(
        object $entity,
        string $property,
        RelationInterface $relation,
        ToManyRelationship $linkage,
        Mode $mode,
    ): array {
        $incoming = [];
        foreach ($linkage->resourceIdentifiers as $identifier) {
            if ($identifier->id !== null) {
                $incoming[StoredIdForms::comparable($identifier->id)] = $this->relatedTypeOf($relation, $identifier);
            }
        }
        $incomingIds = \array_map('strval', \array_keys($incoming));

        // A remove also matches the members its ids resolve to, whose own id may be held in
        // another form than the wire's, such as a Uuid behind an encoder.
        $resolved = [];
        foreach ($mode !== Mode::Remove || $this->relatedResolver !== null ? $incoming : [] as $id => $relatedType) {
            $id = (string) $id;
            $related = $this->resolveRelated($relatedType, $id);
            if ($related !== null) {
                $resolved[$id] = $related;
            }
        }

        if ($mode === Mode::Remove) {
            $remove = \array_fill_keys($incomingIds, true);

            return \array_values(\array_filter(
                $this->currentList($entity, $property),
                fn(object $member): bool => !isset($remove[$this->idOf($member)]) && !\in_array($member, $resolved, true),
            ));
        }

        if ($mode === Mode::Replace) {
            return \array_values($resolved);
        }

        // Mode::Add — append the resolved members, deduplicating on id so add is
        // idempotent (an already-present member is not duplicated).
        $next = [];
        foreach ($this->currentList($entity, $property) as $member) {
            $next[$this->idOf($member)] = $member;
        }
        foreach ($resolved as $id => $member) {
            if (!\in_array($member, $next, true)) {
                $next[$id] = $member;
            }
        }

        return \array_values($next);
    }

    /**
     * The parent's current to-many member list, normalised to a list of objects.
     *
     * @return list<object>
     */
    private function currentList(object $entity, string $property): array
    {
        $current = $entity->{$property} ?? [];

        return \array_values(\array_filter(
            \is_iterable($current) ? [...$current] : [],
            static fn(mixed $member): bool => \is_object($member),
        ));
    }

    /**
     * The identifier's type, which must be one of the relation's related types.
     *
     * @throws RelationshipTypeUnacceptable
     */
    private function relatedTypeOf(RelationInterface $relation, ResourceIdentifier $identifier): string
    {
        if (!\in_array($identifier->type, $relation->relatedTypes(), true)) {
            throw new RelationshipTypeUnacceptable([RelationshipTypeUnacceptable::error($relation, $identifier->type)]);
        }

        return $identifier->type;
    }

    private function resolveRelated(string $relatedType, string $id): ?object
    {
        if ($this->relatedResolver === null) {
            throw new \LogicException(\sprintf(
                'The %s for type "%s" cannot resolve a related object: construct it with a related-object '
                . 'resolver to mutate relationships through it.',
                self::class,
                $this->type,
            ));
        }

        return ($this->relatedResolver)($relatedType, $id);
    }

    /**
     * The JSON:API id of a stored related object — read off its public `id`
     * member, the same shape the seed objects use.
     */
    /**
     * Writes the pivot rows of a `belongsToMany` that stores pivot fields, as a database join
     * would hold them: a member that stays keeps its row, with the writable fields its
     * `meta.pivot` sends updated; a new member gets a row of the fields writable on create;
     * a member that leaves loses its row. A relation positioned by a pivot field gives each
     * row its position, as a replace or an add places the member.
     *
     * @param list<object> $members the parent's members after the write, in linkage order
     */
    private function writePivotRows(object $parent, BelongsToMany $relation, ToManyRelationship $linkage, array $members, Mode $mode): void
    {
        $positionField = $relation->positionField();
        $position = $positionField !== null ? ($relation->pivotField($positionField)?->column() ?? $positionField) : null;
        if ($relation->storedPivotFields() === [] && $position === null) {
            return;
        }

        $storage = $relation->column() ?? $relation->name();
        // The rows live in this persister's store, which its transactions snapshot; writing
        // them makes it the store readers find the parent's rows in.
        $store = $this->store;
        $held = $store->pivotRows($parent, $storage);

        $sent = [];
        foreach ($linkage->resourceIdentifiers as $identifier) {
            $pivot = $identifier->id !== null ? ($identifier->meta['pivot'] ?? []) : null;
            if (\is_array($pivot)) {
                $sent[StoredIdForms::comparable($identifier->id ?? '')] = $pivot;
            }
        }

        $rows = [];
        foreach ($members as $member) {
            // Keyed by the id the member's own store keys it by, the wire id a linkage names.
            $key = StoredIdForms::comparable(InMemoryStore::holding($member)?->idOf($member) ?? $this->idOf($member));
            $creating = !isset($held[$key]);
            $row = $held[$key] ?? [];
            $values = $sent[$key] ?? [];
            foreach ($mode === Mode::Remove ? [] : $relation->writablePivotFields($creating) as $field) {
                if (\array_key_exists($field->name(), $values)) {
                    $row[$field->column() ?? $field->name()] = $field instanceof AbstractFieldValue
                        ? $field->castWireValueFor($values[$field->name()], $creating)
                        : $field->castWireValue($values[$field->name()]);
                }
            }
            $rows[$key] = $row;
        }

        if ($position !== null && $mode !== Mode::Remove) {
            $at = [];
            foreach ($held as $key => $row) {
                $at[(string) $key] = \is_numeric($row[$position] ?? null) ? (int) $row[$position] : 0;
            }
            $order = \array_map(\strval(...), \array_keys($rows));
            $placed = $mode === Mode::Replace ? Positions::forReplace($order) : $at + Positions::forAdd($at, $order);
            foreach ($placed as $key => $value) {
                if (isset($rows[(string) $key])) {
                    $rows[(string) $key][$position] = $value;
                }
            }
        }

        $store->writePivotRows($parent, $storage, $rows);
    }

    private function idOf(object $member): string
    {
        /** @var mixed $id */
        $id = $member->id ?? null;

        // A uuid-like id compares in lower case, as the linkage naming it is.
        return \is_int($id) || \is_string($id) || $id instanceof \Stringable ? StoredIdForms::comparable($id) : (\is_scalar($id) ? (string) $id : \spl_object_hash($member));
    }
}
