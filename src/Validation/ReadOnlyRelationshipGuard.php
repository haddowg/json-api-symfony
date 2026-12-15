<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Validation;

use haddowg\JsonApi\Exception\RelationshipWriteProhibited;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\RejectsReadOnlyRelationshipsInterface;

/**
 * Refuses a create or update body that sends a relationship the client cannot write in
 * that request, when the server opted in (`json_api.reject_read_only_relationships`).
 * Core makes the same check when it hydrates, but the write paths strip the body's
 * relationships before core sees them, so this is the check that runs. It goes before
 * the Validator bridge and before the relation's replace and remove guards, so the `403`
 * wins over a `422` and over `FULL_REPLACEMENT_PROHIBITED` for the same body.
 *
 * @internal
 */
final class ReadOnlyRelationshipGuard
{
    /**
     * @throws RelationshipWriteProhibited naming every offending relationship
     */
    public static function check(object $server, ?AbstractResource $resource, JsonApiRequestInterface $body, bool $creating): void
    {
        if ($resource === null || !$server instanceof RejectsReadOnlyRelationshipsInterface || !$server->rejectsReadOnlyRelationships()) {
            return;
        }

        $data = $body->getResource();
        $relationships = \is_array($data) ? ($data['relationships'] ?? null) : null;
        if (!\is_array($relationships)) {
            return;
        }

        $prohibited = [];
        foreach ($resource->allFields() as $field) {
            if (!$field instanceof RelationInterface || $field->isHidden()) {
                continue;
            }
            if (\array_key_exists($field->name(), $relationships) && $field->isReadOnlyFor($creating, $body)) {
                $prohibited[] = $field->name();
            }
        }

        if ($prohibited !== []) {
            throw new RelationshipWriteProhibited($prohibited);
        }
    }
}
