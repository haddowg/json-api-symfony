<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

use Doctrine\ORM\Mapping\ClassMetadata;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToMany;

/**
 * The warm-up warnings about how an entity-mapped type's id is looked up: an alternate key
 * with no unique mapping, a computed id with no encoder, and a relation storing alternate
 * keys of types that have none. None stops the build, since each can be deliberate.
 *
 * @internal
 */
final class DoctrineAlternateKeyWarnings
{
    /**
     * @param ClassMetadata<object>          $metadata        the entity serving `$type`
     * @param iterable<FieldInterface>       $fields          the type's fields
     * @param \Closure(string): (bool|null) $hasAlternateKey whether a type's `Id` reads an alternate key, `null` when no entity serves it
     *
     * @return list<string>
     */
    public static function of(string $type, ?Id $id, ClassMetadata $metadata, iterable $fields, \Closure $hasAlternateKey): array
    {
        $warnings = [];
        $alternate = DoctrineAlternateKeys::alternateField($metadata, $id);
        if ($alternate !== null && !self::isUnique($metadata, $alternate)) {
            $warnings[] = \sprintf(
                'The id of type "%s" is read from "%s", an alternate key of %s, but its mapping declares no unique column or unique index on it alone. A lookup by id expects one row per value, so declare the column unique.',
                $type,
                $alternate,
                $metadata->getName(),
            );
        }

        if ($id !== null && ($id->column() === null || $id->rendersThroughSerializeHook()) && $id->encoder() === null) {
            $warnings[] = \sprintf(
                'The id of type "%s" is computed or rendered by serializeUsing() and has no encoder, so a wire id is looked up as the primary key of %s exactly as sent. Give the Id an encoder whose decode() returns the primary key.',
                $type,
                $metadata->getName(),
            );
        }

        foreach ($fields as $field) {
            if ((!$field instanceof MorphTo && !$field instanceof MorphToMany) || !$field->storesAlternateKeys()) {
                continue;
            }

            $known = \array_map($hasAlternateKey, $field->relatedTypes());
            if (!\in_array(true, $known, true) && \in_array(false, $known, true)) {
                $warnings[] = \sprintf(
                    'Relation "%s" of type "%s" declares storesAlternateKeys(), but none of its types (%s) reads its id from an alternate key, so its pairs hold primary keys either way.',
                    $field->name(),
                    $type,
                    \implode(', ', $field->relatedTypes()),
                );
            }
        }

        return $warnings;
    }

    /**
     * A member of a field mapping, an array on ORM 2 and an object on ORM 3.
     */
    private static function mappingValue(mixed $mapping, string $key): mixed
    {
        if (\is_array($mapping)) {
            return $mapping[$key] ?? null;
        }

        return \is_object($mapping) && isset($mapping->{$key}) ? $mapping->{$key} : null;
    }

    /**
     * Whether `$field` is mapped unique, or a unique constraint or index covers it alone.
     *
     * @param ClassMetadata<object> $metadata
     */
    private static function isUnique(ClassMetadata $metadata, string $field): bool
    {
        if (self::mappingValue($metadata->getFieldMapping($field), 'unique') === true) {
            return true;
        }

        $column = $metadata->getColumnName($field);
        foreach (['uniqueConstraints', 'indexes'] as $kind) {
            foreach ($metadata->table[$kind] ?? [] as $index) {
                if (!\is_array($index) || ($kind === 'indexes' && !\in_array('unique', (array) ($index['flags'] ?? []), true))) {
                    continue;
                }
                $columns = $index['columns'] ?? null;
                $fields = $index['fields'] ?? null;
                if ($columns === [$column] || $fields === [$field]) {
                    return true;
                }
            }
        }

        return false;
    }
}
