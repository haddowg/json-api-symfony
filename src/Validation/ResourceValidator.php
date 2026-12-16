<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Validation;

use haddowg\JsonApi\Exception\AttributeValueInvalid;
use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship;
use haddowg\JsonApi\Hydrator\Relationship\ToOneRelationship;
use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Constraint\CompareField;
use haddowg\JsonApi\Resource\Constraint\Comparison;
use haddowg\JsonApi\Resource\Constraint\ConstraintInterface;
use haddowg\JsonApi\Resource\Constraint\MaxItems;
use haddowg\JsonApi\Resource\Constraint\MaxProperties;
use haddowg\JsonApi\Resource\Constraint\MinItems;
use haddowg\JsonApi\Resource\Constraint\MinProperties;
use haddowg\JsonApi\Resource\Constraint\Nullable;
use haddowg\JsonApi\Resource\Constraint\Required;
use haddowg\JsonApi\Resource\Constraint\Shape;
use haddowg\JsonApi\Resource\Constraint\When;
use haddowg\JsonApi\Resource\DateMessage;
use haddowg\JsonApi\Resource\DateTimeParser;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Map;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\OneOf;
use haddowg\JsonApi\Resource\Field\PivotRelationInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\MetaShape;
use haddowg\JsonApi\Resource\ObjectValues;
use haddowg\JsonApi\Resource\UnionValue;
use haddowg\JsonApi\Resource\UnionValues;
use haddowg\JsonApi\Resource\ValueTypeMismatch;
use haddowg\JsonApi\Resource\ValueTypes;
use haddowg\JsonApi\Schema\Error\Error;
use haddowg\JsonApi\Schema\Error\ErrorSource;
use haddowg\JsonApi\Validation\SchemaValueValidator;
use haddowg\JsonApiBundle\Server\IdEncoderResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Collection;
use Symfony\Component\Validator\Constraints\Count;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Optional;
use Symfony\Component\Validator\Constraints\Required as RequiredField;
use Symfony\Component\Validator\Constraints\Type;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Runs a resource's declared constraints against an incoming create/update
 * document and raises a {@see ValidationFailed} (`422`) carrying one pointer-bearing
 * {@see Error} per violation. This is the bridge core never had: it stores
 * constraints as metadata but never executes them.
 *
 * Validation is **document-first**: the resource's `attributes` are validated as
 * the request sends them (so a violation maps cleanly to
 * `/data/attributes/<name>`), before hydration touches the entity. Each attribute
 * field's constraints are filtered by the create/update {@see \haddowg\JsonApi\Resource\Constraint\Context}
 * and translated by the {@see ConstraintTranslator}, then wrapped per the
 * {@see Required}/{@see Nullable} resolution into a Symfony {@see Collection}:
 *  - a create-required field is a {@see RequiredField} (present); on update it
 *    relaxes to {@see Optional} (a partial update may omit it). Either way a
 *    supplied string, list or object must be non-empty (`NotBlank`), and a
 *    supplied boolean or number non-null, so `false` and `0` are valid;
 *  - a non-nullable field gets `NotNull`, so an explicit `null` is rejected when
 *    the field is present;
 *  - unknown attributes are ignored (the hydrator ignores them too).
 *
 * The id format helper ({@see \haddowg\JsonApi\Resource\Field\Id::uuid()} / `ulid()`
 * / `numeric()` / `pattern()`) is validated in **both directions**:
 *  - a client-supplied `data.id` is checked against the *owning* resource's id format
 *    (422 at `/data/id`), the create-direction; and
 *  - each relationship **linkage** id is checked against the *related* type's id
 *    format — a `{ "type": T, "id": X }` reference must match type `T`'s id field
 *    constraints, so a malformed linkage id 422s with a pointer at the linkage
 *    (`/data/relationships/<rel>/data[/<n>]/id`). For a polymorphic relation the
 *    format is resolved from the linkage's own `type` member.
 * Both run on the **wire** id, before any decode. Core only declares the format
 * constraints (on each type's id field); this bridge resolves the relevant type →
 * its resource → id field → constraints through the {@see IdEncoderResolver} and
 * executes them.
 *
 * {@see \haddowg\JsonApi\Resource\Constraint\CompareField} (a cross-field rule) is
 * the exception to per-field validation: it is evaluated at the **document** level,
 * after the {@see Collection} pass, because the comparison needs the sibling field's
 * value — which the `Collection` validates in isolation.
 *
 * A {@see Map} attribute (a structured nested object) validates its child
 * constraints by **recursion**: the bridge builds a nested {@see Collection} from
 * the Map's children that mirrors the top-level one (the same `allowExtraFields`,
 * and per-child {@see Required}/{@see Nullable} resolution by create/update
 * context), so a child violation maps to `/data/attributes/<map>/<child>` — Symfony
 * nests the property path (`[address][postcode]`) and the {@see JsonPointerBuilder}
 * already flattens it. This is an *implicit* cascade: a structured attribute's
 * children validate consistently with top-level attributes, with no `Valid` marker.
 * Only one level deep (a Map's direct children); a child that is itself a Map is
 * out of scope here (see ADR 0015).
 *
 * An {@see ArrayList} of {@see Obj} or {@see OneOf} elements validates each element
 * as that shape would validate as an attribute, at `/data/attributes/<list>/<index>`.
 * A write builds every element whole, so a child required on update must be present
 * in each element of a `PATCH` as well as a create.
 *
 * An {@see Obj} open to undeclared members, or bounding how many it carries, is
 * checked wherever it sits by a document-level pass over core's {@see ObjectValues}:
 * its member count at the object, and each undeclared member against the member field
 * at the member's own pointer, built from the key rather than a Symfony property path,
 * which cannot carry a key holding `[` or `]`.
 */
final class ResourceValidator
{
    private const string NOT_AN_OBJECT = 'This value should be an object.';
    private const string UNKNOWN_VARIANT = 'This value is not one of the allowed types.';

    public function __construct(
        private readonly ValidatorInterface $validator,
        private readonly ConstraintTranslator $translator,
        private readonly JsonPointerBuilder $pointers,
        private readonly IdEncoderResolver $idFormats,
        // The core opis value-validator for the Shape composite-schema constraint,
        // wired only when opis/json-schema is installed (null-wired otherwise, so a
        // Shape then documents its OpenAPI shape but is not value-validated).
        private readonly ?SchemaValueValidator $schemaValues = null,
    ) {}

    /**
     * Validates a create/update document against the resource's declared
     * constraints. On an **update** ($creating === false) the existing domain
     * object — already loaded by the handler — is folded in: the wire-form
     * attribute map of the stored resource is **merged** under the incoming
     * partial (an incoming key overrides per key; a key absent from the partial
     * keeps its stored value), and that **merged** map is what both the per-field
     * Collection and the cross-field comparison see. So a cross-field or
     * conditional rule that depends on a sibling the partial did not re-send
     * (e.g. `expiresAt` must be after a stored `publishedAt`) evaluates against
     * the resulting resource state, not the partial-only picture — and a
     * required-on-update field the client legitimately omitted but that is present
     * in stored state no longer spuriously fails (the merged map carries it). A
     * stored value resolving to `null` is **not** folded in (it carries no
     * value to evaluate, and folding it would flip an absent optional into a
     * present-null that trips `NotNull`/the comparison), so it is dropped before
     * the merge — an incoming explicit `null` still overrides because the
     * incoming partial is merged last. A rule declared for updates only skips a
     * stored value the partial left out ({@see sparesUnsent()}, ADR 0127). On create
     * there is no existing object and the incoming document is validated as today
     * (merge-before-validate, ADR 0028).
     *
     * For a `belongsToMany` pivot relation present in the write body, the existing
     * pivot rows (keyed by relation name, read by the handler through the
     * {@see \haddowg\JsonApiBundle\DataProvider\DataProviderInterface::fetchRelationshipPivot()}
     * seam) are folded the same way **per member**: an incoming member already in the
     * relationship validates its MERGED pivot (stored row overlaid by the incoming
     * meta) in the update context, a genuinely-new member validates its incoming meta
     * in the create (new-row) context — superseding the always-create-context band-aid.
     *
     * @param object|null                                        $existingObject the already-loaded domain object on an
     *                                                                           update (null on create), whose stored
     *                                                                           attribute values are folded under the
     *                                                                           incoming partial before validation
     * @param array<string, array<string, array<string, mixed>>> $existingPivots the existing pivot meta of each pivot
     *                                                                           relation in the body, keyed by relation
     *                                                                           name then by related id (empty on create,
     *                                                                           or for a provider that stores no pivot)
     *
     * @throws ValidationFailed when the document violates the resource's constraints
     */
    public function validate(
        AbstractResource $resource,
        JsonApiRequestInterface $request,
        bool $creating,
        ?object $existingObject = null,
        array $existingPivots = [],
    ): void {
        $data = $request->getResource();
        if (!\is_array($data)) {
            return; // a missing/malformed data member is core's concern, raised in hydration
        }

        // An `attributes` member that is not an object carries no attribute to check, but
        // the linkage and pivot values still are.
        $incoming = $data['attributes'] ?? [];
        if (!\is_array($incoming)) {
            $incoming = [];
        }

        // On update, fold the stored resource's wire-form attributes under the
        // incoming partial so the constraints see the MERGED resource state. The wire
        // form renders an empty map as a `\stdClass`; the Symfony constraints read maps
        // as arrays, while the schema pass needs the object.
        $stored = !$creating && $existingObject !== null
            ? $this->storedAttributes($resource, $existingObject, $request)
            : [];
        $attributes = $stored !== []
            ? \array_merge(\array_map(ObjectView::toArray(...), $stored), $incoming)
            : $incoming;
        $wireAttributes = $stored !== [] ? \array_merge($stored, $incoming) : $incoming;

        $errors = $this->attributeErrors($resource->allFields(), $incoming, $attributes, $wireAttributes, $creating, $request);

        // Like a required attribute, a required relation must be sent on a create and may
        // never be sent empty.
        foreach ($this->relationshipPresenceErrors($resource, $data, $creating, $request) as $error) {
            $errors[] = $error;
        }

        // Before any per-field format checking, reject a relationship linkage whose
        // resource `type` is not among the relation's declared related types — a
        // resource-type conflict, the linkage twin of core's create-path
        // ResourceTypeUnacceptable (a `409`). A wrong type pre-empts the `422` format
        // bag below (reporting an id-format violation against a type the relation
        // cannot accept is incoherent — the type is the conflict), so it throws here.
        $this->guardRelationshipTypes($resource, $data);

        // A client-supplied `data.id` is validated against the owning resource's id
        // format (the same constraints `uuid()`/`ulid()`/`numeric()`/`pattern()`
        // declare) — the create-direction of the format helper, before core decodes
        // or stores it.
        $ownIdError = $this->ownIdError($resource, $data);
        if ($ownIdError !== null) {
            $errors[] = $ownIdError;
        }

        // Relationship linkage ids carry the *related* type's id format (not the
        // owning resource's), so each is validated against that type's id field
        // constraints — before any decode — and a malformed one points at the linkage.
        // A belongsToMany pivot relation also validates each member's pivot `meta`
        // against the relation's WRITABLE pivot fields' constraints (a readOnly pivot
        // field supplied in meta is ignored), in the per-member new/existing context:
        // a member already in the relationship merges its stored pivot row under the
        // incoming meta and validates it in the UPDATE context (a writable field absent
        // from meta keeps its stored value — the persister preserves it), while a
        // genuinely-new member validates the incoming meta in the CREATE (new-row)
        // context (a required writable field absent on a new row is still a `422`). The
        // member is "existing" when its related id is in `$existingPivots[<relation>]`.
        foreach ($this->linkageErrors($resource, $data, $existingPivots) as $error) {
            $errors[] = $error;
        }

        // A to-many's linkage is its whole member set, so it must sit within the
        // relation's minItems()/maxItems().
        foreach ($this->resourceCardinalityErrors($resource, $data, $creating, $request) as $error) {
            $errors[] = $error;
        }

        $errors = $this->withTypeMismatches($errors, ValueTypes::mismatchesIn($resource->allFields(), $incoming, $creating, $request));

        if ($errors === []) {
            return;
        }

        throw new ValidationFailed($errors);
    }

    /**
     * The violations of a set of fields' values, as an attribute object validates them: each
     * field's own constraints, presence and nullability, cross-field comparisons, open and
     * bounded objects, `OneOf` variants, union members and `Shape` schemas, each at its
     * `/data/attributes/...` pointer. The JSON type check is the caller's.
     *
     * @param list<FieldInterface>    $fields
     * @param array<array-key, mixed> $incoming       the values the request sent
     * @param array<array-key, mixed> $attributes     the values the constraints see, stored ones folded in on an update
     * @param array<array-key, mixed> $wireAttributes the same in wire form, for the schema pass
     * @param array<string, FieldInterface> $additional each undeclared member an open object takes, by name, to the field validating it
     *
     * @return list<Error>
     */
    private function attributeErrors(array $fields, array $incoming, array $attributes, array $wireAttributes, bool $creating, JsonApiRequestInterface $request, array $additional = []): array
    {
        $constraints = [];
        $compares = [];
        foreach ($fields as $field) {
            if ($field instanceof Id || $field instanceof RelationInterface) {
                continue;
            }
            // The read-only gate is request-aware: a field the author
            // marked `readOnly(fn)` is validated for a caller it is *writable* for and
            // skipped for one it is *read-only* for — so validation and hydration stay
            // consistent. Were this static, a conditionally-read-only field would be
            // validated (e.g. required) but then never hydrated for the same caller,
            // surfacing a spurious 422 the write could never satisfy.
            if ($field->isReadOnlyFor($creating, $request)) {
                continue;
            }

            // The field's incoming (merged) value, or null when absent — used to
            // evaluate a request-aware `when()` condition during presence resolution
            // (a conditionally-required field).
            $value = $attributes[$field->name()] ?? null;
            // A stored list folded in on update is not re-validated element by element:
            // its elements render without their write-only children, so a whole-element
            // check would fail a list the client never sent.
            $sent = $creating || \array_key_exists($field->name(), $incoming);
            $constraints[$field->name()] = $this->fieldConstraint($field, $creating, request: $request, value: $value, elements: $sent, sent: $sent);
            foreach ($this->compareConstraints($field, $creating) as $compare) {
                if ($sent || \array_key_exists($compare->field, $incoming) || !self::sparesUnsent($compare)) {
                    $compares[] = [$field->name(), $compare];
                }
            }
        }

        // An open object's undeclared members each validate against the entry's value field.
        foreach ($additional as $name => $field) {
            $constraints[$name] ??= new Optional($this->fieldConstraint($field, $creating, request: $request, value: $attributes[$name] ?? null)->constraints);
        }

        $errors = [];

        if ($constraints !== []) {
            $violations = $this->validator->validate($attributes, new Collection(fields: $constraints, allowExtraFields: true));
            foreach ($violations as $violation) {
                $errors[] = $this->error((string) $violation->getMessage(), (string) $violation->getPropertyPath());
            }

            // Cross-field rules are validated at the document level, where the sibling
            // value is in scope (the per-field Collection sees each value in isolation).
            foreach ($compares as [$owner, $compare]) {
                $error = $this->compareError($owner, $compare, $attributes);
                if ($error !== null) {
                    $errors[] = $error;
                }
            }
        }

        foreach ($this->objectValueErrors($fields, $incoming, $creating, $request) as $error) {
            $errors[] = $error;
        }

        // A union (OneOf) validates value-dependently — the incoming value selects the
        // variant whose children are then validated — so it
        // runs as a document-level pass (like the cross-field compares) where the value
        // is in scope, not through the static per-field Collection which cannot know
        // which variant's rules apply. A variant child violation maps to
        // /data/attributes/<field>/<child>; a value selecting no variant to
        // /data/attributes/<field>/<discriminator>, or to the field when undiscriminated.
        foreach ($this->oneOfErrors($fields, $attributes, $incoming, $creating, $request) as $error) {
            $errors[] = $error;
        }

        // A Union's rules belong to the member the value's JSON type selects, so core
        // finds each place a member applies and the member's rules run at its pointer.
        foreach ($this->unionErrors(UnionValues::in($fields, $incoming, $creating, $request), $creating, $request) as $error) {
            $errors[] = $error;
        }

        // A Shape constraint carries raw JSON Schema (oneOf/anyOf/allOf of member
        // schemas) that no Symfony rule can translate — its only validator is opis, run
        // through the core SchemaValueValidator. Like OneOf and the compares, it runs as
        // a document-level pass because it validates a whole field value against its
        // composite schema; a leaf violation carries the opis instance pointer appended
        // to /data/attributes/<field>. Skipped entirely when opis is not installed (the
        // validator is null-wired), so a Shape then documents its OpenAPI shape but is
        // not value-validated — the same optional-linter posture opis already has.
        foreach ($this->shapeErrors($fields, $wireAttributes, $incoming, $creating, $request) as $error) {
            $errors[] = $error;
        }

        return $errors;
    }

    /**
     * Validates a declared `meta` object a write sent, as an attribute object is validated:
     * each member it does not declare is refused at its pointer unless the declaration's
     * `additionalProperties` entry opens it, and every declared member, and every member the
     * entry's value field takes, runs its constraints and its JSON type check. `$pointer`
     * locates the object, such as `/meta` or `/data/meta`. A declaration with nothing in it
     * leaves the object unchecked.
     *
     * @return list<Error>
     */
    public function metaErrors(MetaShape $shape, mixed $meta, string $pointer, bool $creating, JsonApiRequestInterface $request): array
    {
        if ($shape->isEmpty()) {
            return [];
        }
        if ($meta !== null && (!\is_array($meta) || (\array_is_list($meta) && $meta !== []))) {
            return [$this->errorAt(self::NOT_AN_OBJECT, $pointer)];
        }
        // Each number is validated in the type its member documents, a whole 5.0 as 5.
        $meta = $shape->normalize($meta ?? []);

        $base = '/data/attributes';
        $errors = [];
        foreach ($shape->undeclared($meta, $base) as $undeclared) {
            $errors[] = $this->errorAt(\sprintf('The member "%s" is not declared.', self::lastSegment($undeclared)), $undeclared);
        }

        $additional = [];
        $of = $shape->additional?->of();
        if ($of !== null) {
            foreach (\array_keys($shape->additionalMembers($meta)) as $name) {
                $additional[$name] = $of;
            }
        }
        $fields = $shape->writableFields($creating, $request);
        $errors = [...$errors, ...$this->attributeErrors($fields, $meta, $meta, $meta, $creating, $request, $additional)];
        $errors = $this->withTypeMismatches($errors, $shape->mismatches($meta, $base, $creating, $request));
        $errors = [...$errors, ...$this->wireFormatErrors($fields, $meta, $base, $errors)];

        return \array_map(fn(Error $error): Error => $this->rebased($error, $base, $pointer), $errors);
    }

    /**
     * Validates a declared `meta` object, throwing the {@see ValidationFailed} its
     * violations make.
     *
     * @throws ValidationFailed
     */
    public function validateMeta(MetaShape $shape, mixed $meta, string $pointer, bool $creating, JsonApiRequestInterface $request): void
    {
        $errors = $this->metaErrors($shape, $meta, $pointer, $creating, $request);
        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }
    }

    /**
     * A value of the right JSON type in a shape its field documents but does not take,
     * such as a date-time with no offset, refused as the hydrator refuses an attribute's:
     * one error at the member, unless another rule already reported it.
     *
     * @param list<FieldInterface>    $fields
     * @param array<array-key, mixed> $values
     * @param list<Error>             $reported
     *
     * @return list<Error>
     */
    private function wireFormatErrors(array $fields, array $values, string $base, array $reported): array
    {
        $pointers = [];
        foreach ($reported as $error) {
            $pointers[$error->source->pointer ?? ''] = true;
        }

        $errors = [];
        foreach ($fields as $field) {
            $value = $values[$field->name()] ?? null;
            if ($value === null) {
                continue;
            }
            try {
                $field->castWireValue($value);
            } catch (\haddowg\JsonApi\Exception\AttributeValueInvalid $invalid) {
                $pointer = $base . '/' . $invalid->attribute;
                if (!isset($pointers[$pointer])) {
                    $errors[] = $this->errorAt($invalid->reason, $pointer);
                }
            }
        }

        return $errors;
    }

    private static function lastSegment(string $pointer): string
    {
        $segments = \explode('/', $pointer);

        return \str_replace(['~1', '~0'], ['/', '~'], (string) \end($segments));
    }

    /**
     * `$error` with a pointer under `$from` moved under `$to`.
     */
    private function rebased(Error $error, string $from, string $to): Error
    {
        $pointer = $error->source->pointer ?? '';
        if ($pointer !== $from && !\str_starts_with($pointer, $from . '/')) {
            return $error;
        }

        return $error->withSource(ErrorSource::fromPointer($to . \substr($pointer, \strlen($from))));
    }

    /**
     * Folds core's JSON type check into the violations, so a value of the wrong type has
     * one error at its pointer, in place of whatever the field's other rules made of it or
     * of anything inside it. A `null` the nullability rule already reported keeps the first of
     * those errors.
     *
     * @param list<Error>             $errors
     * @param list<ValueTypeMismatch> $mismatches
     *
     * @return list<Error>
     */
    private function withTypeMismatches(array $errors, array $mismatches): array
    {
        if ($mismatches === []) {
            return $errors;
        }

        $reported = [];
        foreach ($errors as $error) {
            $reported[$error->source->pointer ?? ''] = true;
        }

        // Each error a mismatch covers gives way to one error for it, placed where the
        // first of them was, so the order stays the document's.
        $merged = [];
        $placed = [];
        foreach ($errors as $error) {
            $pointer = $error->source->pointer ?? '';
            foreach ($mismatches as $index => $mismatch) {
                if (!$mismatch->covers($pointer)) {
                    continue;
                }
                if (!isset($placed[$index])) {
                    $placed[$index] = true;
                    $merged = [...$merged, ...($mismatch->isNull() ? [$error] : [$this->errorAt($this->typeMessage($mismatch), $mismatch->pointer)])];
                }

                continue 2;
            }
            $merged[] = $error;
        }
        foreach ($mismatches as $index => $mismatch) {
            if (!isset($placed[$index]) && !($mismatch->isNull() && isset($reported[$mismatch->pointer]))) {
                $merged = [...$merged, ...[$this->errorAt($this->typeMessage($mismatch), $mismatch->pointer)]];
            }
        }

        return $merged;
    }

    private function typeMessage(ValueTypeMismatch $mismatch): string
    {
        return WireTypeValidator::message($mismatch);
    }

    /**
     * The stored resource's wire-form attribute map: resolves each attribute's
     * serializer closure ({@see AbstractResource::getAttributes()}) against the
     * already-loaded domain object, yielding the same wire representation a read
     * would render. A value resolving to `null` is omitted (a stored null carries
     * no value to fold and would convert an absent optional into a present-null
     * that trips `NotNull`/the cross-field comparison); an incoming explicit null
     * still overrides because the partial is merged on top.
     *
     * @return array<string, mixed> the non-null stored attribute wire values, by name
     */
    private function storedAttributes(AbstractResource $resource, object $existingObject, JsonApiRequestInterface $request): array
    {
        $stored = [];
        foreach ($resource->getAttributes($existingObject, $request) as $name => $resolve) {
            $value = $resolve($existingObject, $request, $name);
            if ($value === null) {
                continue;
            }

            $stored[$name] = $value;
        }

        return $stored;
    }

    /**
     * Validates the linkage of a **relationship-mutation endpoint**
     * (`PATCH`/`POST`/`DELETE …/relationships/<rel>`) against the related type's id
     * format — the same wire-id format check a linkage inside a whole-resource write
     * gets ({@see linkageErrors()}), so the two surfaces agree. The body root *is* the
     * relationship here, so a violation points at `/data/id` (to-one) or
     * `/data/<n>/id` (to-many). A polymorphic linkage resolves its format from each
     * member's own `type`; an empty (clearing) linkage has no id to check.
     *
     * An add ({@see Mode::Add}) or replace ({@see Mode::Replace}) of a pivot relation
     * validates each member's pivot `meta` in the per-member new/existing context: a
     * member whose related id is in `$existingPivot` is already in the relationship, so
     * its stored pivot row is merged under the incoming meta and validated in the
     * UPDATE context (a writable field absent from meta keeps its stored value — the
     * persister reorders the row in place), while a genuinely-new member
     * validates the incoming meta in the CREATE (new-row) context — a required writable
     * pivot field absent on a new row is a `422` before persist (never the DB NOT-NULL
     * `500`). This supersedes the always-create-context band-aid.
     * {@see Mode::Remove} carries no pivot meta, so no pivot validation runs.
     *
     * @param array<string, array<string, mixed>> $existingPivot the relation's existing pivot rows, by related id
     *                                                            (read by the handler through the provider seam; empty
     *                                                            when the relation stores no pivot, so every member is new)
     *
     * @throws ValidationFailed when a linkage id violates the related type's id format
     */
    public function validateRelationshipLinkage(
        RelationInterface $relation,
        ToOneRelationship|ToManyRelationship $linkage,
        Mode $mode = Mode::Replace,
        array $existingPivot = [],
    ): void {
        // Before the id-format bag, reject a linkage whose resource `type` is not an
        // accepted related type of the relation — a `409` resource-type conflict (the
        // linkage twin of core's create-path ResourceTypeUnacceptable). A wrong type
        // pre-empts the format check, so it throws here.
        $this->guardEndpointRelationshipTypes($relation, $linkage);

        $errors = [];

        $isPivot = $mode !== Mode::Remove && $relation instanceof PivotRelationInterface && ($relation->pivotFields() !== [] || !$relation->pivotMetaShape()->isEmpty());

        if ($linkage instanceof ToOneRelationship) {
            $identifier = $linkage->resourceIdentifier;
            if ($identifier !== null) {
                $error = $this->endpointLinkageError($relation, $identifier->type, $identifier->id, null);
                if ($error !== null) {
                    $errors[] = $error;
                }
                if ($isPivot && $relation instanceof PivotRelationInterface) {
                    foreach ($this->endpointMemberPivotErrors($relation, $this->pivotKey($relation, $identifier->type, $identifier->id), $this->pivotMetaIn($identifier->meta), null, $existingPivot) as $metaError) {
                        $errors[] = $metaError;
                    }
                }
            }
        } else {
            foreach ($linkage->resourceIdentifiers as $index => $identifier) {
                $error = $this->endpointLinkageError($relation, $identifier->type, $identifier->id, $index);
                if ($error !== null) {
                    $errors[] = $error;
                }
                if ($isPivot && $relation instanceof PivotRelationInterface) {
                    foreach ($this->endpointMemberPivotErrors($relation, $this->pivotKey($relation, $identifier->type, $identifier->id), $this->pivotMetaIn($identifier->meta), $index, $existingPivot) as $metaError) {
                        $errors[] = $metaError;
                    }
                }
            }

            // Only a replace supplies the whole member set; an add or remove is a delta.
            if ($mode === Mode::Replace) {
                $members = [];
                foreach ($linkage->resourceIdentifiers as $identifier) {
                    $members[] = $this->memberKey($identifier->type, $identifier->id, $identifier->lid);
                }
                foreach ($this->cardinalityErrors($relation, $members, false, '/data') as $error) {
                    $errors[] = $error;
                }
            }
        }

        // Only a replace sets the whole relationship, so only a replace can empty it.
        if ($mode === Mode::Replace) {
            $value = $linkage instanceof ToOneRelationship ? $linkage->resourceIdentifier : $linkage->resourceIdentifiers;
            foreach ($this->validator->validate($value, $this->presentRelationConstraints($relation, false, null, $value)) as $violation) {
                $errors[] = $this->errorAt((string) $violation->getMessage(), '/data');
            }
        }

        if ($errors === []) {
            return;
        }

        throw new ValidationFailed($errors);
    }

    /**
     * The key a member's stored pivot values sit under in the existing pivot map: its id,
     * or for a `MorphToMany`, whose members span types, its type and id.
     */
    private function pivotKey(RelationInterface $relation, string $type, ?string $id): ?string
    {
        if ($id === null) {
            return null;
        }

        return $relation instanceof MorphToMany ? $type . "\0" . $id : $id;
    }

    /**
     * The writable pivot values from a linkage member's `meta`, read from the nested
     * `meta.pivot` (symmetric with how pivot renders on reads and how the OpenAPI
     * request schema types it). A missing or non-array `pivot` yields
     * an empty map.
     *
     * @param array<array-key, mixed> $meta the linkage member's full meta
     *
     * @return array<array-key, mixed>
     */
    private function pivotMetaIn(array $meta): array
    {
        $pivot = $meta['pivot'] ?? [];

        return \is_array($pivot) ? $pivot : [];
    }

    /**
     * Validates ONE relationship-endpoint member's pivot meta in the per-member
     * new/existing context: a member whose related id is in `$existingPivot`
     * is an existing row, so its stored pivot row is merged under the incoming meta and
     * validated in the UPDATE context (a writable field absent from meta keeps its
     * stored value); a member whose id is absent is a new row, validated in the CREATE
     * context. Runs both the per-field pivot Collection and the cross-pivot-field
     * comparisons over the merged meta, pointed at the endpoint linkage meta.
     *
     * @param array<string, mixed>                 $incoming      the parsed per-member pivot meta
     * @param array<string, array<string, mixed>>  $existingPivot the relation's existing pivot rows, by related id
     *
     * @return list<Error>
     */
    private function endpointMemberPivotErrors(PivotRelationInterface $relation, ?string $id, array $incoming, ?int $index, array $existingPivot): array
    {
        $stored = \is_string($id) ? ($existingPivot[$id] ?? null) : null;
        $creating = $stored === null;
        $meta = $stored === null ? $incoming : \array_merge($stored, $incoming);

        $errors = $this->pivotMemberErrors($relation, $incoming, $this->pointers->forRelationshipEndpointLinkageMeta('', $index), $creating);
        foreach ($this->endpointPivotMetaErrors($this->pivotMetaCollection($relation, $creating, $incoming), $meta, $index) as $metaError) {
            $errors[] = $metaError;
        }
        $pointer = fn(string $field): string => $this->pointers->forRelationshipEndpointLinkageMeta('[' . $field . ']', $index);
        $errors = [...$errors, ...$this->unionErrors($this->pivotUnionValues($relation, $incoming, $creating, $pointer), $creating, null)];
        $errors = $this->withTypeMismatches($errors, $this->pivotTypeMismatches($relation, $incoming, $creating, $pointer));
        foreach ($this->pivotCompareErrors(
            $relation,
            $meta,
            $incoming,
            $creating,
            fn(string $owner): string => $this->pointers->forRelationshipEndpointLinkageMeta($owner, $index),
        ) as $compareError) {
            $errors[] = $compareError;
        }

        return $errors;
    }

    /**
     * Validates one relationship-endpoint linkage member's pivot `meta` against the
     * relation's writable pivot fields (the pre-built `$collection`), returning one
     * {@see Error} per violation pointed at the endpoint linkage meta
     * (`/data[/<index>]/meta/<field>`). A `null` collection (non-pivot relation, or no
     * writable pivot field) yields no errors; a readOnly pivot field supplied in meta
     * is ignored (extra fields allowed), exactly as on the whole-resource path.
     *
     * @param array<string, mixed> $meta the parsed per-member pivot meta
     *
     * @return list<Error>
     */
    private function endpointPivotMetaErrors(?Collection $collection, array $meta, ?int $index): array
    {
        if ($collection === null) {
            return [];
        }

        $errors = [];
        foreach ($this->validator->validate($meta, $collection) as $violation) {
            $errors[] = ValidationFailed::describe()->toError(
                detail: (string) $violation->getMessage(),
                source: ErrorSource::fromPointer(
                    $this->pointers->forRelationshipEndpointLinkageMeta((string) $violation->getPropertyPath(), $index),
                ),
            );
        }

        return $errors;
    }

    /**
     * Validates one parsed relationship-endpoint linkage id against the related type's
     * id format, returning the first violation as an {@see Error} pointed at the
     * endpoint body (`/data/id` or `/data/<index>/id`), or `null` when it passes / has
     * no validatable id. The related type is the linkage's own `type` (so a
     * polymorphic relation resolves the right type), falling back to the relation's
     * single declared related type.
     */
    private function endpointLinkageError(RelationInterface $relation, string $linkageType, ?string $id, ?int $index): ?Error
    {
        if (!\is_string($id) || $id === '') {
            return null; // presence/shape is core's concern, not the format bridge's
        }

        $relatedType = $linkageType !== '' ? $linkageType : ($relation->relatedTypes()[0] ?? null);
        if ($relatedType === null) {
            return null;
        }

        $constraints = $this->formatConstraints($relatedType);
        if ($constraints === []) {
            return null; // the related type's id is unconstrained — any id passes
        }

        $violations = $this->validator->validate($id, $constraints);
        if (\count($violations) === 0) {
            return null;
        }

        return ValidationFailed::describe()->toError(
            detail: (string) $violations->get(0)->getMessage(),
            source: ErrorSource::fromPointer($this->pointers->forRelationshipEndpointLinkageId($index)),
        );
    }

    /**
     * Rejects any relationship linkage in a **whole-resource write** body whose
     * resource `type` is not an accepted related type of its relation, raising a
     * `409` {@see RelationshipTypeUnacceptable} carrying one pointer-bearing
     * {@see Error} per offending linkage (`/data/relationships/<rel>/data[/<n>]/type`).
     *
     * The accepted set is the relation's declared {@see RelationInterface::relatedTypes()}:
     * a monomorphic relation declares one type, a polymorphic ({@see \haddowg\JsonApi\Resource\Field\MorphTo})
     * one its full inverse set — so a polymorphic linkage matching *any* declared type
     * is accepted. Every relation declares at least one related type (the type is a
     * mandatory factory argument); the empty-set skip below is defensive only. An
     * absent or non-string `type` is core's concern (presence/shape is the hydrator's),
     * not this conflict guard's; a `null` to-one linkage (clearing) carries no
     * identifier to check.
     *
     * @param array<string, mixed> $data the write body's `data` member
     *
     * @throws RelationshipTypeUnacceptable when a linkage names an unacceptable type
     */
    private function guardRelationshipTypes(AbstractResource $resource, array $data): void
    {
        $relationships = $data['relationships'] ?? null;
        if (!\is_array($relationships) || $relationships === []) {
            return;
        }

        $errors = [];
        foreach ($resource->allFields() as $field) {
            if (!$field instanceof RelationInterface || $field->relatedTypes() === []) {
                continue; // defensive: every relation declares at least one type via make()
            }

            $name = $field->name();
            $relationship = $relationships[$name] ?? null;
            if (!\is_array($relationship) || !\array_key_exists('data', $relationship)) {
                continue;
            }

            $linkage = $relationship['data'];
            if ($field->isToMany()) {
                if (!\is_array($linkage)) {
                    continue;
                }
                foreach (\array_values($linkage) as $index => $member) {
                    $error = $this->linkageTypeError($field, $member, $this->pointers->forLinkageType($name, $index));
                    if ($error !== null) {
                        $errors[] = $error;
                    }
                }

                continue;
            }

            // A null to-one linkage clears the relationship — there is no type to check.
            if ($linkage === null) {
                continue;
            }
            $error = $this->linkageTypeError($field, $linkage, $this->pointers->forLinkageType($name, null));
            if ($error !== null) {
                $errors[] = $error;
            }
        }

        if ($errors === []) {
            return;
        }

        throw new RelationshipTypeUnacceptable($errors);
    }

    /**
     * Rejects a **relationship-mutation endpoint** linkage
     * (`PATCH`/`POST`/`DELETE …/relationships/<rel>`) whose resource `type` is not an
     * accepted related type of the relation — the endpoint twin of
     * {@see guardRelationshipTypes()}. The body root *is* the relationship here, so a
     * violation points at `/data/type` (to-one) or `/data/<n>/type` (to-many). An
     * empty (clearing) linkage carries no identifier.
     *
     * @throws RelationshipTypeUnacceptable when a linkage names an unacceptable type
     */
    private function guardEndpointRelationshipTypes(RelationInterface $relation, ToOneRelationship|ToManyRelationship $linkage): void
    {
        if ($relation->relatedTypes() === []) {
            return; // defensive: every relation declares at least one type via make()
        }

        $errors = [];
        if ($linkage instanceof ToOneRelationship) {
            $identifier = $linkage->resourceIdentifier;
            if ($identifier !== null) {
                $error = $this->endpointLinkageTypeError($relation, $identifier->type, $this->pointers->forRelationshipEndpointLinkageType(null));
                if ($error !== null) {
                    $errors[] = $error;
                }
            }
        } else {
            foreach ($linkage->resourceIdentifiers as $index => $identifier) {
                $error = $this->endpointLinkageTypeError($relation, $identifier->type, $this->pointers->forRelationshipEndpointLinkageType($index));
                if ($error !== null) {
                    $errors[] = $error;
                }
            }
        }

        if ($errors === []) {
            return;
        }

        throw new RelationshipTypeUnacceptable($errors);
    }

    /**
     * The `409` {@see Error} for a whole-resource-write linkage member whose resource
     * `type` is not in the relation's declared related types, or `null` when the type
     * is acceptable / there is nothing to check. The member must be an array carrying a
     * non-empty string `type`; presence/shape otherwise is core's concern.
     *
     * @param array<mixed, mixed>|mixed $member the raw linkage member (`{type, id, meta?}`)
     */
    private function linkageTypeError(RelationInterface $relation, mixed $member, string $pointer): ?Error
    {
        if (!\is_array($member)) {
            return null;
        }

        $type = $member['type'] ?? null;
        if (!\is_string($type) || $type === '') {
            return null; // presence/shape is core's concern, not this conflict guard's
        }

        return $this->typeConflictError($relation, $type, $pointer);
    }

    /**
     * The `409` {@see Error} for a relationship-endpoint linkage whose resource `type`
     * is not in the relation's declared related types, or `null` when the type is
     * acceptable / absent (an empty `type` is left to core).
     */
    private function endpointLinkageTypeError(RelationInterface $relation, string $type, string $pointer): ?Error
    {
        if ($type === '') {
            return null; // presence/shape is core's concern, not this conflict guard's
        }

        return $this->typeConflictError($relation, $type, $pointer);
    }

    /**
     * The `409` resource-type-conflict {@see Error} for a linkage `type` that is not in
     * the relation's accepted related types, or `null` when it is. Mirrors core's
     * create-path {@see \haddowg\JsonApi\Exception\ResourceTypeUnacceptable} status and
     * code (`409` / `RESOURCE_TYPE_UNACCEPTABLE`) for consistency, with the pointer
     * locating the offending relationship linkage.
     */
    private function typeConflictError(RelationInterface $relation, string $type, string $pointer): ?Error
    {
        if (\in_array($type, $relation->relatedTypes(), true)) {
            return null;
        }

        return RelationshipTypeUnacceptable::error($relation, $type, $pointer);
    }

    /**
     * Validates a client-supplied `data.id` against the owning resource's id format —
     * the create-direction twin of the linkage validation. An absent or non-string id
     * is left to core (a generated/store-provided id never reaches here as a wire
     * string); a well-formed-but-format-violating client id 422s with a `/data/id`
     * pointer. A resource whose id declares no format passes any client id.
     *
     * Only validated when the type **accepts** a client id ({@see Id::allowsClientId()}):
     * a forbidden type rejects *any* supplied id outright as core's `403`
     * `ClientGeneratedIdNotSupported`, so format-checking it here would pre-empt that
     * `403` with a `422` for malformed ids only — two statuses for the same forbidden
     * type, depending on a format it ignores. For a forbidden type the format is
     * irrelevant; the `403` is returned uniformly.
     *
     * @param array<string, mixed> $data the write body's `data` member
     */
    private function ownIdError(AbstractResource $resource, array $data): ?Error
    {
        $id = $data['id'] ?? null;
        if (!\is_string($id) || $id === '') {
            return null;
        }

        if (!$this->idFormats->allowsClientIdFor($resource::$type)) {
            return null; // a forbidden type 403s on any supplied id — format is moot
        }

        $constraints = $this->formatConstraints($resource::$type);
        if ($constraints === []) {
            return null;
        }

        $violations = $this->validator->validate($id, $constraints);
        if (\count($violations) === 0) {
            return null;
        }

        return ValidationFailed::describe()->toError(
            detail: (string) $violations->get(0)->getMessage(),
            source: ErrorSource::fromPointer('/data/id'),
        );
    }

    /**
     * Validates each relationship linkage id in the write body against the related
     * type's id format. A monomorphic relation resolves the format from its single
     * declared related type; a polymorphic ({@see \haddowg\JsonApi\Resource\Field\MorphTo})
     * one resolves it from each linkage's own `type` member. A linkage whose `id` is
     * absent or not a string is left to core (presence/shape is the hydrator's
     * concern); a well-formed id that violates the related type's format 422s with a
     * pointer at the linkage. A related type with no declared id format passes any id.
     *
     * @param array<string, mixed>                               $data           the write body's `data` member
     * @param array<string, array<string, array<string, mixed>>> $existingPivots the existing pivot meta per relation name, by related id
     *
     * @return list<Error>
     */
    private function linkageErrors(AbstractResource $resource, array $data, array $existingPivots = []): array
    {
        $relationships = $data['relationships'] ?? null;
        if (!\is_array($relationships) || $relationships === []) {
            return [];
        }

        $errors = [];
        foreach ($resource->allFields() as $field) {
            if (!$field instanceof RelationInterface) {
                continue;
            }

            $name = $field->name();
            $relationship = $relationships[$name] ?? null;
            if (!\is_array($relationship) || !\array_key_exists('data', $relationship)) {
                continue;
            }

            $existingPivot = $existingPivots[$name] ?? [];

            $linkage = $relationship['data'];
            if ($field->isToMany()) {
                if (!\is_array($linkage)) {
                    continue;
                }
                foreach (\array_values($linkage) as $index => $member) {
                    $error = $this->linkageError($field, $member, $name, $index);
                    if ($error !== null) {
                        $errors[] = $error;
                    }
                    foreach ($this->pivotMetaErrors($field, $member, $name, $index, $existingPivot) as $metaError) {
                        $errors[] = $metaError;
                    }
                }

                continue;
            }

            // A null to-one linkage clears the relationship — there is no id to check.
            if ($linkage === null) {
                continue;
            }
            $error = $this->linkageError($field, $linkage, $name, null);
            if ($error !== null) {
                $errors[] = $error;
            }
            foreach ($this->pivotMetaErrors($field, $linkage, $name, null, $existingPivot) as $metaError) {
                $errors[] = $metaError;
            }
        }

        return $errors;
    }

    /**
     * The presence violations of the relations a write must send: one a create leaves
     * out points at `/data/relationships/<rel>`, and a `null` to-one or empty to-many
     * linkage sent for a required relation points at its `data`. A partial update may
     * leave any relation out. A relation read-only for this caller is not checked.
     *
     * @param array<string, mixed> $data the write body's `data` member
     *
     * @return list<Error>
     */
    private function relationshipPresenceErrors(AbstractResource $resource, array $data, bool $creating, JsonApiRequestInterface $request): array
    {
        $relationships = $data['relationships'] ?? null;
        $relationships = \is_array($relationships) ? $relationships : [];

        $constraints = [];
        $linkages = [];
        foreach ($resource->allFields() as $field) {
            if (!$field instanceof RelationInterface || $field->isReadOnlyFor($creating, $request)) {
                continue;
            }

            $name = $field->name();
            $relationship = $relationships[$name] ?? null;
            $sent = \is_array($relationship) && \array_key_exists('data', $relationship);
            $linkage = $sent ? $relationship['data'] : null;
            if (!$this->hasRequired($field, $creating, $request, $linkage)) {
                continue;
            }

            $present = $this->presentRelationConstraints($field, $creating, $request, $linkage);
            $constraints[$name] = $creating ? new RequiredField($present) : new Optional($present);
            if ($sent) {
                $linkages[$name] = $linkage;
            }
        }

        if ($constraints === []) {
            return [];
        }

        $errors = [];
        foreach ($this->validator->validate($linkages, new Collection(fields: $constraints, allowExtraFields: true)) as $violation) {
            \preg_match('/^\[(.*)\]$/', (string) $violation->getPropertyPath(), $match);
            $pointer = '/data/relationships/' . \str_replace(['~', '/'], ['~0', '~1'], $match[1] ?? '');
            $errors[] = $this->errorAt(
                (string) $violation->getMessage(),
                $violation->getCode() === Collection::MISSING_FIELD_ERROR ? $pointer : $pointer . '/data',
            );
        }

        return $errors;
    }

    /**
     * The rules a sent linkage of a required relation must pass: a to-one may not be
     * `null` and a to-many may not be empty, unless the relation is also nullable. A
     * to-many whose own minItems() already refuses an empty set reports it once, with
     * that bound's message.
     *
     * @return list<\Symfony\Component\Validator\Constraint>
     */
    private function presentRelationConstraints(RelationInterface $relation, bool $creating, ?JsonApiRequestInterface $request, mixed $linkage): array
    {
        if (!$this->hasRequired($relation, $creating, $request, $linkage)) {
            return [];
        }
        $nullable = $this->hasNullable($relation, $creating, $request, $linkage);

        if ($relation->isToMany()) {
            foreach ($relation->constraints() as $constraint) {
                if ($constraint instanceof MinItems && $constraint->value >= 1 && $constraint->context()->appliesTo($creating)) {
                    return [];
                }
            }

            return [new NotBlank(allowNull: $nullable)];
        }

        return $nullable ? [] : [new NotNull()];
    }

    /**
     * The minItems()/maxItems() violations of each to-many linkage in a whole-resource
     * write, pointed at `/data/relationships/<rel>/data`. A relation the body omits, or
     * one that is read-only for this caller, is not checked.
     *
     * @param array<string, mixed> $data the write body's `data` member
     *
     * @return list<Error>
     */
    private function resourceCardinalityErrors(AbstractResource $resource, array $data, bool $creating, JsonApiRequestInterface $request): array
    {
        $relationships = $data['relationships'] ?? null;
        if (!\is_array($relationships) || $relationships === []) {
            return [];
        }

        $errors = [];
        foreach ($resource->allFields() as $field) {
            if (!$field instanceof RelationInterface || !$field->isToMany() || $field->isReadOnlyFor($creating, $request)) {
                continue;
            }

            $relationship = $relationships[$field->name()] ?? null;
            $linkage = \is_array($relationship) ? $relationship['data'] ?? null : null;
            if (!\is_array($linkage)) {
                continue;
            }

            $members = [];
            foreach (\array_values($linkage) as $index => $member) {
                $members[] = \is_array($member)
                    ? $this->memberKey($member['type'] ?? null, $member['id'] ?? null, $member['lid'] ?? null)
                    : "\0" . $index;
            }

            $pointer = '/data/relationships/' . \str_replace(['~', '/'], ['~0', '~1'], $field->name()) . '/data';
            foreach ($this->cardinalityErrors($field, $members, $creating, $pointer) as $error) {
                $errors[] = $error;
            }
        }

        return $errors;
    }

    /**
     * One error per minItems()/maxItems() bound the supplied member set breaks. The
     * write applies a deduplicated set, so a repeated member counts once.
     *
     * @param list<string> $members a key per supplied member
     *
     * @return list<Error>
     */
    private function cardinalityErrors(RelationInterface $relation, array $members, bool $creating, string $pointer): array
    {
        $constraints = [];
        foreach ($relation->constraints() as $constraint) {
            if (!($constraint instanceof MinItems || $constraint instanceof MaxItems) || !$constraint->context()->appliesTo($creating)) {
                continue;
            }
            foreach ($this->translator->translate($constraint) as $symfonyConstraint) {
                $constraints[] = $symfonyConstraint;
            }
        }

        if ($constraints === []) {
            return [];
        }

        $errors = [];
        foreach ($this->validator->validate(\array_values(\array_unique($members)), $constraints) as $violation) {
            $errors[] = ValidationFailed::describe()->toError(
                detail: (string) $violation->getMessage(),
                source: ErrorSource::fromPointer($pointer),
            );
        }

        return $errors;
    }

    /**
     * A key identifying one linkage member for the distinct-member count.
     */
    private function memberKey(mixed $type, mixed $id, mixed $lid): string
    {
        return \json_encode([$type, $id, $id === null ? $lid : null], \JSON_THROW_ON_ERROR);
    }

    /**
     * Validates one linkage member's pivot `meta` against the relation's WRITABLE
     * pivot fields' constraints, returning one {@see Error} per violation pointed at
     * the linkage meta (`/data/relationships/<rel>/data[/<index>]/meta/<field>`). A
     * non-pivot relation, a non-array member, or a member with no `meta` yields no
     * errors. A readOnly pivot field supplied in `meta` is ignored — it is not in the
     * writable set the Collection validates, and the Collection allows extra fields —
     * so it never raises a violation (consistent with how a readOnly attribute is
     * handled).
     *
     * The context resolves **per member**: a member whose related id is in
     * `$existingPivot` is already in the relationship, so its stored pivot row is
     * merged under the incoming meta (`array_merge(stored, incoming)`) and validated in
     * the UPDATE context — a writable field absent from meta keeps its stored value
     * (the persister preserves it in place), so it does not spuriously fail a
     * required-on-create rule. A member whose related id is absent is a genuinely-new
     * association row, validated in the CREATE (new-row) context — a required writable
     * pivot field absent on it is a `422` (a new row would have no value for it), never
     * the DB NOT-NULL `500`. This supersedes the always-create-context band-aid the
     * pivot-writes work introduced.
     *
     * @param array<mixed, mixed>|mixed                $member        the raw linkage member (`{type, id, meta?}`)
     * @param array<string, array<string, mixed>>      $existingPivot the relation's existing pivot rows, by related id
     *
     * @return list<Error>
     */
    private function pivotMetaErrors(RelationInterface $relation, mixed $member, string $name, ?int $index, array $existingPivot = []): array
    {
        if (!$relation instanceof PivotRelationInterface || ($relation->pivotFields() === [] && $relation->pivotMetaShape()->isEmpty())) {
            return [];
        }
        if (!\is_array($member)) {
            return [];
        }

        $memberMeta = $member['meta'] ?? [];
        $meta = \is_array($memberMeta) ? $this->pivotMetaIn($memberMeta) : [];
        $incomingMeta = $meta;

        // A member already in the relationship merges its stored pivot row under the
        // incoming meta and validates in the update context; a new member validates
        // the incoming meta alone in the create context.
        $id = $member['id'] ?? null;
        $memberType = $member['type'] ?? null;
        $key = \is_string($id) ? $this->pivotKey($relation, \is_string($memberType) ? $memberType : '', $id) : null;
        $stored = $key !== null ? ($existingPivot[$key] ?? null) : null;
        $creating = $stored === null;
        $meta = $stored === null ? $meta : \array_merge($stored, $meta);

        $errors = $this->pivotMemberErrors($relation, $incomingMeta, $this->pointers->forLinkageMeta($name, '', $index), $creating);
        $collection = $this->pivotMetaCollection($relation, $creating, $incomingMeta);
        if ($collection === null) {
            return $errors; // no writable pivot fields → nothing more to validate
        }

        foreach ($this->validator->validate($meta, $collection) as $violation) {
            $errors[] = ValidationFailed::describe()->toError(
                detail: (string) $violation->getMessage(),
                source: ErrorSource::fromPointer(
                    $this->pointers->forLinkageMeta($name, (string) $violation->getPropertyPath(), $index),
                ),
            );
        }
        $pointer = fn(string $field): string => $this->pointers->forLinkageMeta($name, '[' . $field . ']', $index);
        $errors = [...$errors, ...$this->unionErrors($this->pivotUnionValues($relation, $incomingMeta, $creating, $pointer), $creating, null)];
        $errors = $this->withTypeMismatches($errors, $this->pivotTypeMismatches($relation, $incomingMeta, $creating, $pointer));

        // Cross-pivot-field comparisons over the merged meta (the pivot analogue of the
        // attribute compare loop), pointed at the linkage meta.
        foreach ($this->pivotCompareErrors(
            $relation,
            $meta,
            $incomingMeta,
            $creating,
            fn(string $owner): string => $this->pointers->forLinkageMeta($name, $owner, $index),
        ) as $compareError) {
            $errors[] = $compareError;
        }

        return $errors;
    }

    /**
     * The members of a linkage member's `meta.pivot` the relation does not declare, each a
     * `422` at its pointer, unless the pivot's `additionalProperties` entry opens the
     * object, when each such member is checked against the entry's value field instead.
     *
     * @param array<array-key, mixed> $incoming the member's incoming pivot meta
     *
     * @return list<Error>
     */
    private function pivotMemberErrors(PivotRelationInterface $relation, array $incoming, string $pointer, bool $creating): array
    {
        $shape = $relation->pivotMetaShape();
        $errors = [];
        foreach ($shape->undeclared($incoming, $pointer) as $undeclared) {
            $errors[] = $this->errorAt(\sprintf('The member "%s" is not declared.', self::lastSegment($undeclared)), $undeclared);
        }
        $of = $shape->additional?->of();
        if ($of === null) {
            return $errors;
        }
        $mismatches = [];
        foreach ($shape->additionalMembers($incoming) as $member => $value) {
            $mismatches = [...$mismatches, ...ValueTypes::mismatchesOf($of, $value, $pointer . '/' . \str_replace(['~', '/'], ['~0', '~1'], $member), $creating)];
        }

        return $this->withTypeMismatches($errors, $mismatches);
    }

    /**
     * The pivot values a linkage member sent whose JSON type their pivot field does not
     * take. Only the sent values are checked; a stored row folded in was valid when written.
     *
     * @param array<array-key, mixed>  $meta    the member's incoming pivot meta
     * @param \Closure(string): string $pointer maps a pivot field name to its meta pointer
     *
     * @return list<ValueTypeMismatch>
     */
    private function pivotTypeMismatches(PivotRelationInterface $relation, array $meta, bool $creating, \Closure $pointer): array
    {
        $mismatches = [];
        foreach ($relation->writablePivotFields($creating) as $field) {
            if (\array_key_exists($field->name(), $meta)) {
                $mismatches = [...$mismatches, ...ValueTypes::mismatchesOf($field, $meta[$field->name()], $pointer($field->name()), $creating)];
            }
        }

        return $mismatches;
    }

    /**
     * The places a union member applies in the pivot values a linkage member sent, as
     * {@see pivotTypeMismatches()} finds the values of the wrong type.
     *
     * @param array<array-key, mixed>  $meta    the member's incoming pivot meta
     * @param \Closure(string): string $pointer maps a pivot field name to its meta pointer
     *
     * @return list<UnionValue>
     */
    private function pivotUnionValues(PivotRelationInterface $relation, array $meta, bool $creating, \Closure $pointer): array
    {
        $places = [];
        foreach ($relation->writablePivotFields($creating) as $field) {
            if (\array_key_exists($field->name(), $meta)) {
                $places = [...$places, ...UnionValues::of($field, $meta[$field->name()], $pointer($field->name()), $creating)];
            }
        }

        return $places;
    }

    /**
     * Builds the {@see Collection} validating a pivot relation's WRITABLE pivot
     * fields' `meta`, mirroring the top-level attribute Collection: each writable
     * field is wrapped by the same {@see fieldConstraint()} (so its
     * Required/Optional and Nullable resolution honours the create/update context),
     * and unknown keys — including a supplied readOnly pivot field — are ignored
     * (`allowExtraFields: true`). Returns `null` when the relation has no writable
     * pivot field in this context (nothing to validate).
     *
     * @param array<array-key, mixed> $incoming the pivot meta the member sent
     */
    private function pivotMetaCollection(PivotRelationInterface $relation, bool $creating, array $incoming): ?Collection
    {
        $fields = [];
        foreach ($relation->writablePivotFields($creating) as $field) {
            $fields[$field->name()] = $this->fieldConstraint($field, $creating, sent: $creating || \array_key_exists($field->name(), $incoming));
        }

        return $fields === [] ? null : new Collection(fields: $fields, allowExtraFields: true);
    }

    /**
     * Validates the cross-field comparisons ({@see CompareField}) a relation's writable
     * pivot fields declare, over the **merged** pivot meta — the document-level analogue
     * of the attribute {@see compareError()} loop, scoped to pivot meta. Because the
     * meta is already merged (stored row overlaid by incoming), a comparison
     * against a sibling pivot field the partial did not re-send evaluates against the
     * member's resulting pivot state, not the partial alone. The pointer is built by the
     * caller's `$pointer` closure so the same machinery serves the whole-resource linkage
     * pointer (`/data/relationships/<rel>/data[/<n>]/meta/<owner>`) and the
     * relationship-endpoint one (`/data[/<n>]/meta/<owner>`).
     *
     * @param array<string, mixed>      $meta     the merged per-member pivot meta
     * @param array<array-key, mixed>   $incoming the pivot meta the member sent
     * @param \Closure(string): string  $pointer  maps a bracketed owner (`[position]`) to its meta pointer
     *
     * @return list<Error>
     */
    private function pivotCompareErrors(PivotRelationInterface $relation, array $meta, array $incoming, bool $creating, \Closure $pointer): array
    {
        $errors = [];
        foreach ($relation->writablePivotFields($creating) as $field) {
            foreach ($this->compareConstraints($field, $creating) as $compare) {
                if (!$creating && !\array_key_exists($field->name(), $incoming) && !\array_key_exists($compare->field, $incoming) && self::sparesUnsent($compare)) {
                    continue;
                }
                $detail = $this->compareViolation($field->name(), $compare, $meta);
                if ($detail === null) {
                    continue;
                }

                $errors[] = ValidationFailed::describe()->toError(
                    detail: $detail,
                    source: ErrorSource::fromPointer($pointer('[' . $field->name() . ']')),
                );
            }
        }

        return $errors;
    }

    /**
     * Validates one linkage `{type, id}` reference's id against the related type's id
     * format, returning the first violation as an {@see Error} pointed at the linkage
     * (or `null` when it passes / has no validatable id). The related type is the
     * linkage's own `type` member when present (so a polymorphic relation resolves
     * the right type), else the relation's single declared related type.
     */
    private function linkageError(RelationInterface $field, mixed $linkage, string $relation, ?int $index): ?Error
    {
        if (!\is_array($linkage)) {
            return null;
        }

        $id = $linkage['id'] ?? null;
        if (!\is_string($id) || $id === '') {
            return null; // presence/shape is core's concern, not the format bridge's
        }

        $relatedType = \is_string($linkage['type'] ?? null) && $linkage['type'] !== ''
            ? $linkage['type']
            : ($field->relatedTypes()[0] ?? null);
        if ($relatedType === null) {
            return null;
        }

        $constraints = $this->formatConstraints($relatedType);
        if ($constraints === []) {
            return null; // the related type's id is unconstrained — any id passes
        }

        $violations = $this->validator->validate($id, $constraints);
        if (\count($violations) === 0) {
            return null;
        }

        return ValidationFailed::describe()->toError(
            detail: (string) $violations->get(0)->getMessage(),
            source: ErrorSource::fromPointer($this->pointers->forLinkageId($relation, $index)),
        );
    }

    /**
     * The translated Symfony constraints enforcing a type's id format, from the id
     * field's declared format VOs ({@see ConstraintInterface}s the `uuid()` / `ulid()`
     * / `numeric()` / `pattern()` shortcuts append). Empty when the type's id is
     * unconstrained.
     *
     * @return list<\Symfony\Component\Validator\Constraint>
     */
    private function formatConstraints(string $type): array
    {
        $constraints = [];
        foreach ($this->idFormats->formatConstraintsFor($type) as $constraint) {
            foreach ($this->translator->translate($constraint) as $symfonyConstraint) {
                $constraints[] = $symfonyConstraint;
            }
        }

        return $constraints;
    }

    /**
     * The entity-level pass: validates the hydrated entity against the resource's
     * {@see EntityConstraintInterface} constraints (uniqueness and the like, which
     * need the persisted object, not the request document). The write handler calls
     * this after hydration, and after a relationship endpoint applies its change, in
     * the update context and before commit; it is a no-op for a resource that
     * declares none.
     *
     * @throws ValidationFailed when the entity violates an entity-level constraint
     */
    public function validateEntity(AbstractResource $resource, object $entity, bool $creating): void
    {
        $constraints = [];
        foreach ($resource->allFields() as $field) {
            foreach ($field->constraints() as $constraint) {
                if (!$constraint instanceof EntityConstraintInterface || !$constraint->context()->appliesTo($creating)) {
                    continue;
                }
                foreach ($this->translator->translate($constraint) as $symfonyConstraint) {
                    $constraints[] = $symfonyConstraint;
                }
            }
        }

        if ($resource instanceof DeclaresEntityConstraintsInterface) {
            foreach ($resource->entityConstraints() as $constraint) {
                if (!$constraint->context()->appliesTo($creating)) {
                    continue;
                }
                foreach ($this->translator->translate($constraint) as $symfonyConstraint) {
                    $constraints[] = $symfonyConstraint;
                }
            }
        }

        if ($constraints === []) {
            return;
        }

        $violations = $this->validator->validate($entity, $constraints);
        if (\count($violations) === 0) {
            return;
        }

        $errors = [];
        foreach ($violations as $violation) {
            $errors[] = $this->entityError($resource, (string) $violation->getMessage(), (string) $violation->getPropertyPath());
        }

        throw new ValidationFailed($errors);
    }

    /**
     * An entity violation's error. Its path is a bare property name (e.g. `email`), so
     * a class-level violation with none points at the resource object, one naming a
     * relationship at that relationship, and any other at the attribute.
     */
    private function entityError(AbstractResource $resource, string $detail, string $path): Error
    {
        if ($path !== '' && $resource->relationNamed($path) === null) {
            return $this->error($detail, '[' . $path . ']');
        }

        return ValidationFailed::describe()->toError(
            detail: $detail,
            source: ErrorSource::fromPointer($path === '' ? '/data' : '/data/relationships/' . \str_replace(['~', '/'], ['~0', '~1'], $path)),
        );
    }

    private function errorAt(string $detail, string $pointer): Error
    {
        // A date the cast refused keeps its translation key and example.
        $date = DateMessage::recognise($detail);

        return ValidationFailed::describe()->toError(
            detail: $detail,
            context: $date?->context() ?? [],
            source: ErrorSource::fromPointer($pointer),
            detailVariant: $date?->detailVariant(AttributeValueInvalid::describe()->code) ?? '',
        );
    }

    private function error(string $detail, string $bracketedPath): Error
    {
        return ValidationFailed::describe()->toError(
            detail: $detail,
            source: ErrorSource::fromPointer($this->pointers->forAttribute($bracketedPath)),
        );
    }

    /**
     * @param array<mixed, mixed> $attributes
     */
    private function compareError(string $owner, CompareField $compare, array $attributes): ?Error
    {
        $detail = $this->compareViolation($owner, $compare, $attributes);

        return $detail === null ? null : $this->error($detail, '[' . $owner . ']');
    }

    /**
     * The detail message of a violated cross-field comparison, or `null` when the
     * comparison holds or cannot run (a value absent or null — presence is the Required
     * rule's concern, not this one's). Context-free so both the attribute path (which
     * points at `/data/attributes/<owner>`) and the pivot-meta path (which points at a
     * linkage meta pointer) reuse the same comparison and message.
     *
     * @param array<mixed, mixed> $values
     */
    private function compareViolation(string $owner, CompareField $compare, array $values): ?string
    {
        if (!\array_key_exists($owner, $values) || !\array_key_exists($compare->field, $values)) {
            return null;
        }

        $value = $values[$owner];
        $other = $values[$compare->field];
        if ($value === null || $other === null || $this->satisfies($compare->operator, $value, $other)) {
            return null;
        }

        return \sprintf('This value should be %s the value of "%s".', $this->describe($compare->operator), $compare->field);
    }

    private function satisfies(Comparison $operator, mixed $value, mixed $other): bool
    {
        [$left, $right] = $this->comparable($value, $other);
        $order = $left <=> $right;

        return match ($operator) {
            Comparison::EqualTo => $order === 0,
            Comparison::NotEqualTo => $order !== 0,
            Comparison::GreaterThan => $order > 0,
            Comparison::GreaterThanOrEqual => $order >= 0,
            Comparison::LessThan => $order < 0,
            Comparison::LessThanOrEqual => $order <= 0,
        };
    }

    /**
     * Coerces a pair of raw attribute values to a comparable pair: two numbers, two
     * dates, or — failing both — the raw values for a string/loose comparison. A
     * spaceship over the result compares by value (dates chronologically).
     *
     * @return array{mixed, mixed}
     */
    private function comparable(mixed $value, mixed $other): array
    {
        if (\is_numeric($value) && \is_numeric($other)) {
            return [(float) $value, (float) $other];
        }

        $date = $this->asDate($value);
        $otherDate = $this->asDate($other);
        if ($date !== null && $otherDate !== null) {
            return [$date, $otherDate];
        }

        return [$value, $other];
    }

    private function asDate(mixed $value): ?\DateTimeImmutable
    {
        return DateTimeParser::tryParse($value);
    }

    private function describe(Comparison $operator): string
    {
        return match ($operator) {
            Comparison::EqualTo => 'equal to',
            Comparison::NotEqualTo => 'not equal to',
            Comparison::GreaterThan => 'greater than',
            Comparison::GreaterThanOrEqual => 'greater than or equal to',
            Comparison::LessThan => 'less than',
            Comparison::LessThanOrEqual => 'less than or equal to',
        };
    }

    /**
     * The cross-field comparison constraints declared on a field, filtered by context.
     *
     * @return list<CompareField>
     */
    private function compareConstraints(FieldInterface $field, bool $creating): array
    {
        $compares = [];
        foreach ($field->constraints() as $constraint) {
            if ($constraint instanceof CompareField && $constraint->context()->appliesTo($creating)) {
                $compares[] = $constraint;
            }
        }

        return $compares;
    }

    /**
     * @param bool $descend whether to descend into a {@see Map} child's own children;
     *                      true at the top level, false one level in so the cascade
     *                      stops at a Map's direct children
     * @param ?JsonApiRequestInterface $request the inbound request threaded into a
     *                                           widened {@see \haddowg\JsonApi\Resource\Constraint\When}
     *                                           condition (null on the filter/pivot/id paths — the
     *                                           documented MVP boundary)
     * @param mixed $value the field's incoming value (or null when absent), used to
     *                     evaluate a widened `when()` condition during presence
     *                     resolution so a *conditionally*-required field (a `Required`
     *                     wrapped in a `When` whose condition holds for the caller) is
     *                     required for the matching caller
     * @param bool $whole    whether the field belongs to a value written whole (a
     *                       structured list element), so its presence is required on
     *                       update as on create
     * @param bool $elements whether a structured list's elements are validated
     * @param bool $sent     whether the request sent the value; false for a stored one
     *                       folded in on an update, which the rules declared for updates
     *                       only leave alone ({@see sparesUnsent()})
     */
    private function fieldConstraint(FieldInterface $field, bool $creating, bool $descend = true, ?JsonApiRequestInterface $request = null, mixed $value = null, bool $whole = false, bool $elements = true, bool $sent = true): RequiredField|Optional
    {
        $constraints = $this->presentValueConstraints($field, $creating, $descend, $request, $value, $elements, $sent);

        // Presence is only mandatory on create; a partial update never requires a member,
        // except inside a value it writes whole.
        return ($creating || $whole) && $this->hasRequired($field, $creating, $request, $value)
            ? new RequiredField($constraints)
            : new Optional($constraints);
    }

    /**
     * The rules a present value of the field must pass: its value rules, led by the
     * non-empty or non-null rule its presence and nullability call for.
     *
     * @return list<\Symfony\Component\Validator\Constraint>
     */
    private function presentValueConstraints(FieldInterface $field, bool $creating, bool $descend, ?JsonApiRequestInterface $request, mixed $value, bool $elements, bool $sent = true): array
    {
        $constraints = $this->valueConstraints($field, $creating, $descend, $request, $elements, $sent);

        $isRequired = $this->hasRequired($field, $creating, $request, $value, $sent);
        $isNullable = $this->hasNullable($field, $creating, $request, $value);

        if ($isRequired) {
            // Present on create, plus non-empty or non-null per the field's type.
            \array_unshift($constraints, ...$this->requiredValue($field, $isNullable, $constraints));
        } elseif (!$isNullable) {
            // A present optional field that is not nullable may not be explicit null.
            \array_unshift($constraints, new NotNull());
        }

        return $constraints;
    }

    /**
     * The value rule behind a required field, matching core's projection of
     * {@see Required}: a string, list or object may not be empty, while a boolean,
     * number, `OneOf` or `Union` only has to be non-null, so `false` and `0` pass.
     * `NotBlank` would reject `false`. A nullable required field accepts `null` either
     * way. A union's string or list member refuses an empty value in {@see unionErrors()}.
     *
     * When the field's own value rules already demand at least one item, property or
     * character, an empty value would fail both; the minimum's message is the more
     * specific, so it alone reports the empty value and only `null` is left to check.
     *
     * @param list<\Symfony\Component\Validator\Constraint> $valueConstraints
     *
     * @return list<\Symfony\Component\Validator\Constraint>
     */
    private function requiredValue(FieldInterface $field, bool $nullable, array $valueConstraints): array
    {
        $nonEmpty = ValueTypes::requiredRefusesEmpty($field) && !$this->demandsNonEmpty($valueConstraints);

        if ($nonEmpty) {
            return [new NotBlank(allowNull: $nullable)];
        }

        return $nullable ? [] : [new NotNull()];
    }

    /**
     * @param list<\Symfony\Component\Validator\Constraint> $constraints
     */
    private function demandsNonEmpty(array $constraints): bool
    {
        foreach ($constraints as $constraint) {
            if (($constraint instanceof Count || $constraint instanceof Length) && ($constraint->min ?? 0) >= 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param bool $descend whether a {@see Map} field's children are validated by a
     *                      nested Collection; false stops the cascade one level in
     * @param ?JsonApiRequestInterface $request threaded into a widened {@see \haddowg\JsonApi\Resource\Constraint\When}
     *                                           condition (null on the filter/pivot/id paths)
     * @param bool $elements whether a structured {@see ArrayList}'s elements are validated
     * @param bool $sent     whether the request sent the value ({@see sparesUnsent()})
     *
     * @return list<\Symfony\Component\Validator\Constraint>
     */
    private function valueConstraints(FieldInterface $field, bool $creating, bool $descend = true, ?JsonApiRequestInterface $request = null, bool $elements = true, bool $sent = true): array
    {
        $constraints = [];

        // A structured attribute (Map or the single-value Obj) validates its children
        // by recursion: a nested Collection mirroring the top-level one carries the
        // per-child rules, so a child violation maps to /data/attributes/<field>/<child>.
        // One level only — a child that is itself structured is not descended into here
        // ($descend is false one level in), which also bounds the recursion.
        if ($descend && ($field instanceof Map || $field instanceof Obj)) {
            $constraints[] = $this->nestedCollection($field, $creating, $request, elements: $elements, sent: $sent);
        }

        // A structured list validates its elements at any depth: each element is a fresh
        // level of its own, so the declaration tree bounds the recursion.
        if ($elements && $field instanceof ArrayList && $field->element() !== null) {
            $constraints[] = $this->elementsConstraint($field->element(), $creating, $request);
        }

        foreach ($field->constraints() as $constraint) {
            if (!$constraint->context()->appliesTo($creating)) {
                continue;
            }
            if (!$sent && self::sparesUnsent($constraint)) {
                continue;
            }
            if ($constraint instanceof Required || $constraint instanceof Nullable) {
                continue; // resolved by fieldConstraint(), not translated as a value rule
            }
            if ($field instanceof Obj && ($constraint instanceof MinProperties || $constraint instanceof MaxProperties)) {
                continue; // counted wherever the object sits, by objectValueErrors()
            }
            if ($constraint instanceof CompareField) {
                continue; // cross-field; validated at the document level, not per-field
            }
            if ($constraint instanceof EntityConstraintInterface) {
                continue; // validated against the hydrated entity, not the document
            }
            if ($constraint instanceof Shape) {
                continue; // a composite-schema (oneOf/anyOf/allOf) carrier of raw JSON
                // Schema; not translatable to a Symfony rule — validated by the
                // core opis SchemaValueValidator in the document-level pass below
            }
            foreach ($this->translator->translate($constraint, $request) as $symfonyConstraint) {
                $constraints[] = $symfonyConstraint;
            }
        }

        return $field instanceof DateTime ? self::onlyForWireDates($field, $constraints) : $constraints;
    }

    /**
     * Applies a date field's rules only to a value in the shape the field documents. A
     * string the field refuses is left for core's cast to answer with its own
     * ATTRIBUTE_VALUE_INVALID, so a bound never judges `next year` first.
     *
     * @param list<\Symfony\Component\Validator\Constraint> $constraints
     *
     * @return list<\Symfony\Component\Validator\Constraint>
     */
    private static function onlyForWireDates(DateTime $field, array $constraints): array
    {
        if ($constraints === []) {
            return [];
        }

        return [new Callback(callback: static function (mixed $value, ExecutionContextInterface $context) use ($field, $constraints): void {
            if (\is_string($value) && $value !== '' && $field->tryParseWire($value) === null) {
                return;
            }

            $context->getValidator()->inContext($context)->validate($value, $constraints);
        })];
    }

    /**
     * Builds the nested {@see Collection} validating a {@see Map}'s direct children,
     * mirroring the top-level attribute Collection: each child is wrapped by the same
     * {@see fieldConstraint()} (so its Required/Optional and Nullable resolution
     * honours the create/update context exactly as a top-level field would), and
     * unknown keys are ignored (`allowExtraFields: true`). The recursion is one level
     * deep by design — a child that is itself a {@see Map} is out of scope here, so a
     * nested Map's *own* children are not
     * descended into, which also guards against unbounded recursion.
     */
    private function nestedCollection(Map|Obj $structured, bool $creating, ?JsonApiRequestInterface $request = null, bool $whole = false, bool $elements = true, bool $sent = true): Collection
    {
        $fields = [];
        foreach ($structured->children() as $child) {
            // A Map child's *visibility* (read-only / hidden) is an explicit non-goal
            // of request-aware predicates, so this skip
            // stays static; only the child's `when()` condition sees the request,
            // which is why the request still threads into fieldConstraint() below. A
            // list element's skip follows core's hydration instead (skipsChild()).
            if ($this->skipsChild($child, $creating, $request, $whole)) {
                continue;
            }

            // descend: false — one level only; a nested Map child's own children are
            // not validated here, which also bounds the recursion.
            $fields[$child->name()] = $this->fieldConstraint($child, $creating, descend: false, request: $request, whole: $whole, elements: $elements, sent: $sent);
        }

        return new Collection(fields: $fields, allowExtraFields: true);
    }

    /**
     * Whether a child is left out of its parent's nested Collection. An element of a
     * structured list is built by core's hydration, which skips a child read-only for
     * this caller, so its validation follows the same request-aware rule.
     */
    private function skipsChild(FieldInterface $child, bool $creating, ?JsonApiRequestInterface $request, bool $whole): bool
    {
        return $whole && $request !== null
            ? $child->isReadOnlyFor($creating, $request)
            : $child->isReadOnly($creating);
    }

    /**
     * Validates each element of a structured {@see ArrayList} at `[<index>]` under the
     * list: an {@see Obj} element through the same nested Collection an `Obj` attribute
     * gets, a {@see OneOf} element through the variant it selects, as the
     * {@see oneOfErrors()} pass does for an attribute. A scalar or `null` element is a
     * violation at the element. A value that is not a list, and an element sent as a
     * list, are left to core's hydration, which rejects both with their own pointers.
     */
    private function elementsConstraint(Obj|OneOf $element, bool $creating, ?JsonApiRequestInterface $request): Callback
    {
        $objCollection = $element instanceof Obj ? $this->nestedCollection($element, $creating, $request, whole: true) : null;

        return new Callback(callback: function (mixed $list, ExecutionContextInterface $context) use ($element, $objCollection, $creating, $request): void {
            if (!\is_array($list) || !\array_is_list($list)) {
                return;
            }

            foreach ($list as $index => $item) {
                $path = '[' . $index . ']';
                if (!\is_array($item)) {
                    $context->buildViolation(self::NOT_AN_OBJECT)->atPath($path)->addViolation();

                    continue;
                }
                if ($item !== [] && \array_is_list($item)) {
                    continue;
                }

                $collection = $objCollection;
                if ($element instanceof OneOf) {
                    $variant = $element->variantOf($item);
                    if ($variant === null) {
                        $context->buildViolation(self::UNKNOWN_VARIANT)->atPath($path . self::discriminatorPath($element))->addViolation();

                        continue;
                    }
                    $collection = $this->variantCollection($variant, $item, $creating, $request, whole: true);
                }

                if ($collection !== null) {
                    $context->getValidator()->inContext($context)->atPath($path)->validate($item, $collection);
                }
            }
        });
    }

    /**
     * Where a value selecting no variant is reported, below the union's own path: at its
     * discriminator when it has one, otherwise at the value itself.
     */
    private static function discriminatorPath(OneOf $union): string
    {
        $discriminator = $union->discriminatorName();

        return $discriminator === null ? '' : '[' . $discriminator . ']';
    }

    /**
     * The nested {@see Collection} validating a {@see OneOf} variant's children against
     * the value that selected it, so a child's `when()` condition sees its own value.
     *
     * @param array<array-key, mixed> $value
     */
    private function variantCollection(Obj $variant, array $value, bool $creating, ?JsonApiRequestInterface $request, bool $whole = false, bool $elements = true, bool $sent = true): Collection
    {
        $fields = [];
        foreach ($variant->children() as $child) {
            if ($this->skipsChild($child, $creating, $request, $whole)) {
                continue;
            }
            $fields[$child->name()] = $this->fieldConstraint($child, $creating, descend: false, request: $request, value: $value[$child->name()] ?? null, whole: $whole, elements: $elements, sent: $sent);
        }

        return new Collection(fields: $fields, allowExtraFields: true);
    }

    /**
     * Validates every {@see Obj} value core's {@see ObjectValues} finds in the attributes
     * the request sent: its member count against its `minProperties()` /
     * `maxProperties()` at the object, then each undeclared member of an open object
     * against the member field at `<object>/<key>`, the key escaped as a JSON Pointer
     * token. A member's own nested violations extend that pointer.
     *
     * @param array<array-key, mixed> $incoming the attributes the request sent
     *
     * @param list<FieldInterface> $fields
     *
     * @return list<Error>
     */
    private function objectValueErrors(array $fields, array $incoming, bool $creating, JsonApiRequestInterface $request): array
    {
        $errors = [];
        foreach (ObjectValues::in($fields, $incoming, $creating, $request) as $object) {
            $counts = [];
            foreach ($object->memberCounts($creating) as $count) {
                foreach ($this->translator->translate($count, $request) as $symfonyConstraint) {
                    $counts[] = $symfonyConstraint;
                }
            }
            if ($counts !== []) {
                foreach ($this->validator->validate($object->value, $counts) as $violation) {
                    $errors[] = $this->errorAt((string) $violation->getMessage(), $object->pointer);
                }
            }

            if ($object->memberField === null) {
                continue;
            }
            foreach ($object->additional as $key => $member) {
                $constraints = $this->presentValueConstraints($object->memberField, $creating, true, $request, $member, true);
                foreach ($this->validator->validate($member, $constraints) as $violation) {
                    $errors[] = $this->errorAt(
                        (string) $violation->getMessage(),
                        $this->pointers->appendPropertyPath($object->memberPointer($key), (string) $violation->getPropertyPath()),
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * Validates each present {@see OneOf} attribute value-dependently: the incoming
     * value selects the variant, whose children are then validated through a nested
     * Collection mirroring the {@see Map}/{@see Obj} cascade (one level, same
     * create/update presence resolution; an undiscriminated union is written whole, so a
     * member its update requires must be present). An array value selecting no variant
     * yields one error at `/data/attributes/<field>/<discriminator>`, or at
     * `/data/attributes/<field>` for an undiscriminated union; a non-array value one at
     * `/data/attributes/<field>`. Absent or explicit-null values are the main pass's
     * concern (presence / nullability), so they are skipped here.
     *
     * @param array<string, mixed>    $attributes the merged incoming attribute map
     * @param array<array-key, mixed> $incoming   the attributes the request sent
     *
     * @param list<FieldInterface> $fields
     *
     * @return list<Error>
     */
    private function oneOfErrors(array $fields, array $attributes, array $incoming, bool $creating, JsonApiRequestInterface $request): array
    {
        $errors = [];
        foreach ($fields as $field) {
            if (!$field instanceof OneOf) {
                continue;
            }
            if (!\array_key_exists($field->name(), $attributes) || $field->isReadOnlyFor($creating, $request)) {
                continue;
            }

            $value = $attributes[$field->name()];
            if ($value === null) {
                continue;
            }
            if (!\is_array($value)) {
                $errors[] = $this->error(self::NOT_AN_OBJECT, '[' . $field->name() . ']');

                continue;
            }

            $variant = $field->variantOf($value);
            if ($variant === null) {
                $errors[] = $this->error(self::UNKNOWN_VARIANT, '[' . $field->name() . ']' . self::discriminatorPath($field));

                continue;
            }

            // An undiscriminated union is written whole, so an update must carry
            // everything the variant requires.
            $elements = $creating || \array_key_exists($field->name(), $incoming);
            $violations = $this->validator->validate($value, $this->variantCollection($variant, $value, $creating, $request, whole: $field->writesWhole(), elements: $elements, sent: $elements));
            foreach ($violations as $violation) {
                $errors[] = $this->error((string) $violation->getMessage(), '[' . $field->name() . ']' . (string) $violation->getPropertyPath());
            }
        }

        return $errors;
    }

    /**
     * Validates each place core's {@see UnionValues} found against the rules of the member
     * its value selected, at the place's pointer, so a list member's element violation
     * lands at `<union>/<index>`. A place of a required union refuses an empty string or
     * list, unless the member's own minimum already reports it.
     *
     * @param list<UnionValue> $places
     *
     * @return list<Error>
     */
    private function unionErrors(array $places, bool $creating, ?JsonApiRequestInterface $request): array
    {
        $errors = [];
        foreach ($places as $place) {
            $constraints = $this->valueConstraints($place->member, $creating, request: $request);
            if ($place->nonEmpty && !$this->demandsNonEmpty($constraints)) {
                \array_unshift($constraints, new NotBlank());
            }
            foreach ($this->validator->validate($place->value, $constraints) as $violation) {
                $errors[] = $this->errorAt(
                    (string) $violation->getMessage(),
                    $this->pointers->appendPropertyPath($place->pointer, (string) $violation->getPropertyPath()),
                );
            }
        }

        return $errors;
    }

    /**
     * Validates each present attribute carrying a {@see Shape} constraint against that
     * constraint's composite JSON Schema (oneOf/anyOf/allOf of raw member schemas),
     * through the core {@see SchemaValueValidator} (opis). A {@see Shape} is a raw-schema
     * carrier no Symfony rule can translate, so — like {@see OneOf} and the cross-field
     * compares — it validates value-dependently at the document level, not through the
     * static per-field Collection. Each returned {@see Error} already carries the opis
     * instance pointer appended to `/data/attributes/<field>`.
     *
     * A no-op when opis is not installed (`$this->schemaValues === null`), so a Shape
     * still documents its OpenAPI shape but is not value-validated — the same optional
     * posture the opis structural linter has. Absent or explicit-null values are the
     * main pass's concern (presence / nullability), so they are skipped here.
     *
     * An incoming value is validated as the client sent it, with JSON objects kept as
     * objects ({@see ObjectView}), so an empty `{}` satisfies `type: object` and an
     * empty `[]` does not.
     *
     * @param array<array-key, mixed> $attributes the merged attribute map, stored values in wire form
     * @param array<array-key, mixed> $incoming   the attributes the request sent
     *
     * @param list<FieldInterface> $fields
     *
     * @return list<Error>
     */
    private function shapeErrors(array $fields, array $attributes, array $incoming, bool $creating, JsonApiRequestInterface $request): array
    {
        if ($this->schemaValues === null) {
            return []; // opis not installed — a Shape documents but does not validate
        }

        $objects = null;
        $errors = [];
        foreach ($fields as $field) {
            if ($field instanceof Id || $field instanceof RelationInterface) {
                continue;
            }
            if (!\array_key_exists($field->name(), $attributes) || $field->isReadOnlyFor($creating, $request)) {
                continue;
            }

            $value = $attributes[$field->name()];
            if ($value === null) {
                continue; // nullability is the main pass's concern, not the shape's
            }

            foreach ($field->constraints() as $constraint) {
                if (!$constraint instanceof Shape || !$constraint->context()->appliesTo($creating)) {
                    continue;
                }
                if (!$creating && !\array_key_exists($field->name(), $incoming) && self::sparesUnsent($constraint)) {
                    continue;
                }
                if (\array_key_exists($field->name(), $incoming)) {
                    $objects ??= $this->objectAttributes($request);
                    $value = $this->objectValue($objects, $field->name(), $value);
                }
                foreach ($this->schemaValues->validate(
                    $constraint->contribute(Schema::create()),
                    $value,
                    '/data/attributes/' . $field->name(),
                ) as $error) {
                    $errors[] = $error;
                }
            }
        }

        return $errors;
    }

    /**
     * The request's `data.attributes` with JSON objects kept as objects, by name;
     * empty when the body offers no such view.
     *
     * @return array<array-key, mixed>
     */
    private function objectAttributes(JsonApiRequestInterface $request): array
    {
        $data = ObjectView::dataOf($request);
        $attributes = $data instanceof \stdClass ? ($data->attributes ?? null) : null;

        return $attributes instanceof \stdClass ? (array) $attributes : [];
    }

    /**
     * The object-preserving form of an incoming attribute value. Falls back to the
     * associative value when the object view doesn't hold the same value, e.g. after
     * a listener rewrote the parsed body.
     *
     * @param array<array-key, mixed> $objects
     */
    private function objectValue(array $objects, string $name, mixed $value): mixed
    {
        if (\array_key_exists($name, $objects) && ObjectView::toArray($objects[$name]) === $value) {
            return $objects[$name];
        }

        return $value;
    }

    /**
     * Whether the field is required in this context — resolving a {@see Required}
     * declared directly **or** wrapped in a {@see When} whose (widened) condition
     * holds for this caller and value. The latter is how a *conditionally*
     * required field — `when(fn($v, $req) => …, fn($f) => $f->required())` — gates
     * presence on the request: an admin omitting it then 422s while another caller is
     * unaffected. The `When` condition receives the incoming value (null when absent)
     * and the request, matching the execution-site signature.
     */
    private function hasRequired(FieldInterface $field, bool $creating, ?JsonApiRequestInterface $request = null, mixed $value = null, bool $sent = true): bool
    {
        return $this->hasPresenceRule($field, Required::class, $creating, $request, $value, $sent);
    }

    private function hasNullable(FieldInterface $field, bool $creating, ?JsonApiRequestInterface $request = null, mixed $value = null): bool
    {
        return $this->hasPresenceRule($field, Nullable::class, $creating, $request, $value);
    }

    /**
     * Whether a presence rule of `$ruleClass` ({@see Required}/{@see Nullable}) applies
     * in this context, looking both at the field's own constraints and inside any
     * {@see When} whose condition holds for the caller/value — the seam that lets a
     * `when()`-wrapped presence rule be request-aware.
     *
     * @param class-string<ConstraintInterface> $ruleClass
     */
    private function hasPresenceRule(FieldInterface $field, string $ruleClass, bool $creating, ?JsonApiRequestInterface $request, mixed $value, bool $sent = true): bool
    {
        foreach ($field->constraints() as $constraint) {
            if (!$constraint->context()->appliesTo($creating)) {
                continue;
            }
            if (!$sent && self::sparesUnsent($constraint)) {
                continue;
            }
            if ($constraint instanceof $ruleClass) {
                return true;
            }
            // A presence rule nested in a `When` applies only when the condition
            // holds for this caller — the request-aware conditional-required seam.
            if ($constraint instanceof When && ($constraint->condition)($value, $request) === true) {
                foreach ($constraint->constraints as $inner) {
                    if ($inner instanceof $ruleClass && $inner->context()->appliesTo($creating)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Whether a rule leaves alone the stored value of a member an update didn't send. A
     * rule declared for updates only narrows what an update may send, and a create or the
     * server may have stored a value outside it. A `When` still runs: its condition can
     * read the rest of the request.
     */
    private static function sparesUnsent(ConstraintInterface $constraint): bool
    {
        return !$constraint->context()->onCreate && !$constraint instanceof When;
    }
}
