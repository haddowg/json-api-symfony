<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Operation;

use haddowg\JsonApi\Exception\AdditionProhibited;
use haddowg\JsonApi\Exception\FullReplacementProhibited;
use haddowg\JsonApi\Exception\MembershipChangeProhibited;
use haddowg\JsonApi\Exception\RelationshipTypeInappropriate;
use haddowg\JsonApi\Exception\RemovalProhibited;

/**
 * Points a relationship refusal at the linkage in the body it arrived in. A relationship
 * endpoint's body, and a relationship operation's in an Atomic Operations batch, is the
 * linkage itself, so a refusal raised while handling one points at `/data`. The guards, a
 * persister and a hook all raise the resource form, `/data/relationships/<name>`, since
 * none of them knows which body it is checking, and the handler converts it here.
 *
 * @internal
 */
final class RelationshipRefusals
{
    /**
     * Runs a relationship endpoint's `$write`, rethrowing a refusal in its endpoint form.
     *
     * @template T
     *
     * @param \Closure(): T $write
     *
     * @return T
     */
    public static function atRelationship(\Closure $write): mixed
    {
        try {
            return $write();
        } catch (FullReplacementProhibited $refusal) {
            throw FullReplacementProhibited::atRelationship($refusal->relationshipName);
        } catch (RemovalProhibited $refusal) {
            throw RemovalProhibited::atRelationship($refusal->relationshipName);
        } catch (AdditionProhibited $refusal) {
            throw AdditionProhibited::atRelationship($refusal->relationshipName);
        } catch (MembershipChangeProhibited $refusal) {
            throw MembershipChangeProhibited::atRelationship($refusal->relationshipName);
        } catch (RelationshipTypeInappropriate $refusal) {
            throw RelationshipTypeInappropriate::atRelationship($refusal->relationshipName, $refusal->currentRelationshipType, $refusal->expectedRelationshipType);
        }
    }
}
