<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Validation;

use haddowg\JsonApi\Exception\FilterValueInvalid;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\DateMessage;
use haddowg\JsonApi\Resource\Filter\AcceptsList;
use haddowg\JsonApi\Resource\Filter\DateFilterValue;
use haddowg\JsonApi\Resource\Filter\DateRange;
use haddowg\JsonApi\Resource\Filter\FilterDirective;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Filter\FilterMatcher;
use haddowg\JsonApi\Resource\Filter\Range;
use haddowg\JsonApi\Resource\Filter\WhereMorph;
use haddowg\JsonApiBundle\DataProvider\FilterPaths;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Validates client-supplied `filter[<key>]` values against the **value
 * constraints** a filter declares ({@see FilterInterface::constraints()}, the
 * `numeric()` / `integer()` / `uuid()` / `boolean()` / `pattern()` / `constrain()`
 * builders on a value-carrying filter), *before* the filter reaches a data
 * provider. A violating value is a clean `400`
 * {@see FilterValueInvalid} (a bad query *parameter*, located by
 * `source.parameter` on `filter[<key>]`) — turning the provider's unhelpful
 * default for a mistyped value (a silent non-match in memory and on a loosely-typed
 * database, or a Doctrine PDO error — a `500` — on a strict driver) into a
 * deliberate client error.
 *
 * This is the filter-value twin of the {@see ResourceValidator}: it reuses the
 * same {@see ConstraintTranslator} bridge that gives a resource's attribute
 * constraints teeth, so the filter shortcuts need no new translator cases. Like
 * that bridge it is **optional** — wired only when `symfony/validator` is
 * installed; absent it the {@see \haddowg\JsonApiBundle\Operation\CrudOperationHandler}'s
 * injected validator is `null` and a constrained filter behaves exactly as
 * today (its constraints are inert), matching how the validator bridge degrades.
 *
 * Only the **client-supplied** values present in the request are validated, never
 * a filter's author-set `default()` — the handler hands this validator the raw
 * requested `filter` map, before core's `FilterDefaults::apply()` folds the
 * defaults in, so a server-declared default value is trusted and never re-checked.
 *
 * A filter's value may be a single scalar ({@see \haddowg\JsonApi\Resource\Filter\Where}),
 * a set — an array, or a delimited string for an `IN`-style filter
 * ({@see \haddowg\JsonApi\Resource\Filter\WhereIn} et al.) — or the structured
 * `{min?, max?}` of a {@see \haddowg\JsonApi\Resource\Filter\Range}/`DateRange`.
 * Each **scalar member** is validated against the constraints individually, so a
 * per-id rule like `integer()` applies to every member of `filter[id]=1,banana,3`,
 * and a `Range`'s per-bound rule applies to each present bound — an open
 * (blank/absent) bound is left unvalidated so `filter[price][max]=` does not `400`.
 *
 * Requested keys resolve through core's {@see FilterMatcher}, so a filter family's
 * key is validated against the constraints of the filter it resolves to. A filter
 * that {@see AcceptsList accepts a list} reads its members through
 * {@see \haddowg\JsonApi\Resource\Filter\ListValue::values()}, so a value of the
 * wrong shape is a `400` here whether or not the filter declares constraints.
 */
final class FilterValueValidator
{
    public function __construct(
        private readonly ValidatorInterface $validator,
        private readonly ConstraintTranslator $translator,
    ) {}

    /**
     * Validates each client-supplied filter value present in `$requested` against
     * the matching declared filter's value constraints, throwing on the first
     * filter whose value violates them.
     *
     * The `$requested` map is the **raw** request filter map
     * ({@see \haddowg\JsonApi\Operation\QueryParameters::$filter}) — not the
     * default-folded one — so an author-set `default()` is never validated. A
     * requested key with no matching declared filter is left untouched (the
     * unrecognised-key `400` is the provider's concern, raised later in the
     * {@see \haddowg\JsonApiBundle\DataProvider\CriteriaApplier}); a filter that
     * declares no constraints is skipped, so it costs nothing.
     *
     * @param array<array-key, mixed> $requested the request's raw `filter[<key>]` map
     * @param list<FilterInterface>   $filters   the declared filter vocabulary to match against
     * @param ?JsonApiRequestInterface $request  the request, which a filter family needs to resolve a key
     * @param ?FilterPaths             $paths    resolves a matched traversal filter's path, so a relationship leaf validates against the related id's format
     *
     * @throws FilterValueInvalid when a client-supplied value violates its filter's constraints, a list filter's value is not a list it accepts, a filter taking a single value is sent a list, or a range's value is not an object of single-valued bounds
     */
    public function validate(array $requested, array $filters, ?JsonApiRequestInterface $request = null, ?FilterPaths $paths = null): void
    {
        foreach ($requested as $key => $value) {
            $key = (string) $key;
            $filter = FilterMatcher::match($filters, $key, $request);
            if ($filter === null) {
                continue;
            }
            // Core's directives() makes the same shape check later; running it first keeps
            // a list sent to a single-value filter, or a malformed range, from reaching the
            // per-member checks below.
            FilterDirective::for($filter, $key, $value);
            $filter = $paths?->resolve($filter) ?? $filter;

            if ($filter instanceof WhereMorph && $filter->resolvedTarget() !== null) {
                $this->validateMorph($filter, $value);

                continue;
            }

            $list = $filter instanceof AcceptsList ? $filter->listValue() : null;
            $members = $list?->values($key, $value);

            // A comparison or list filter over a date field reads each value as that date,
            // so a malformed one is refused with the field's message, one per value.
            $date = DateFilterValue::fieldFor($filter, $paths?->fields() ?? []);
            if ($date !== null) {
                $messages = [];
                foreach ($members ?? $this->members($filter, $value) as $member) {
                    $invalid = $member === '' ? null : DateFilterValue::invalid($date, $member);
                    if ($invalid !== null) {
                        $messages[] = $invalid;
                    }
                }
                if ($messages !== []) {
                    throw new FilterValueInvalid($key, $messages);
                }

                continue;
            }

            $constraints = $this->symfonyConstraints($filter);
            if ($constraints === []) {
                // An unconstrained filter costs nothing. A DateRange always carries
                // its RFC 3339 shape Pattern, so it never reaches this short-circuit.
                continue;
            }

            $messages = [];
            if ($filter instanceof Range) {
                $messages = $this->boundMessages($filter, $value, $constraints);
            } else {
                foreach ($members ?? $this->members($filter, $value) as $member) {
                    foreach ($this->validator->validate($member, $constraints) as $violation) {
                        $messages[] = (string) $violation->getMessage();
                    }
                }
            }

            if ($messages !== []) {
                throw new FilterValueInvalid($key, $messages);
            }
        }
    }

    /**
     * A {@see WhereMorph}'s value: its shape and type through the filter itself, then each
     * id against the id format of the type the request names, which only the request can
     * tell.
     *
     * @throws FilterValueInvalid
     */
    private function validateMorph(WhereMorph $filter, mixed $value): void
    {
        ['type' => $type, 'ids' => $ids] = $filter->requested($value);

        $constraints = [];
        foreach ($filter->idConstraints($type) as $constraint) {
            foreach ($this->translator->translate($constraint) as $symfonyConstraint) {
                $constraints[] = $symfonyConstraint;
            }
        }
        if ($constraints === []) {
            return;
        }

        $messages = [];
        foreach ($ids ?? [] as $id) {
            foreach ($this->validator->validate($id, $constraints) as $violation) {
                $messages[] = (string) $violation->getMessage();
            }
        }

        if ($messages !== []) {
            throw new FilterValueInvalid($filter->key() . '][id', $messages);
        }
    }

    /**
     * The translated Symfony constraints enforcing a filter's declared value
     * constraints. Each core {@see \haddowg\JsonApi\Resource\Constraint\ConstraintInterface}
     * is run through the same {@see ConstraintTranslator} the attribute bridge uses.
     *
     * A filter's value constraints always apply (there is no create/update
     * document context for a query parameter), so — unlike the attribute bridge —
     * they are **not** filtered by `context()->appliesTo()`; each declared
     * constraint is translated and validated unconditionally.
     *
     * @return list<Constraint>
     */
    private function symfonyConstraints(FilterInterface $filter): array
    {
        $constraints = [];
        foreach ($filter->constraints() as $constraint) {
            // Filter-side validation passes no request to translate(): a widened
            // `when($value, $request)` condition on a filter constraint receives a
            // null request here (the documented MVP boundary) — the
            // request-aware visibility/authz axis is the headline, filter-side
            // conditional vocabulary stays static for now.
            foreach ($this->translator->translate($constraint) as $symfonyConstraint) {
                $constraints[] = $symfonyConstraint;
            }
        }

        return $constraints;
    }

    /**
     * The scalar members of a filter value to validate individually: a single
     * scalar is wrapped as a one-element list; an `IN`-style set is each element of
     * the array, or — for a delimited string — each split-and-trimmed token. The
     * splitting mirrors the in-memory `ArrayFilterHandler`/Doctrine handlers, so a
     * per-member rule validates the exact tokens the provider would query against.
     * A `null` member (e.g. an empty token) is skipped — emptiness/presence is not
     * this validator's concern.
     *
     * @return list<mixed>
     */
    private function members(FilterInterface $filter, mixed $value): array
    {
        if (\is_array($value)) {
            return \array_values(\array_filter($value, static fn(mixed $member): bool => $member !== null));
        }

        // An IN-style filter exposes a `delimiter` and carries a delimited string
        // ("1,2,3"); split it into the per-member tokens the provider would. A
        // plain Where carries a single scalar — validated whole.
        $delimiter = $this->delimiterFor($filter);
        if ($delimiter !== null && \is_string($value)) {
            $separator = $delimiter !== '' ? $delimiter : ',';

            // Only spaces and tabs pad a member; a newline stays part of it.
            return \array_values(\array_map(static fn(string $member): string => \trim($member, " \t"), \explode($separator, $value)));
        }

        return [$value];
    }

    /**
     * The PRESENT, non-blank bounds of a {@see \haddowg\JsonApi\Resource\Filter\Range}
     * value — the nested `{min?, max?}` array — keyed by bound name. A blank (`''`) or
     * absent bound is open-ended, so it is treated as **absent** and never validated
     * (matching the in-memory and Doctrine `bound()` semantics — `filter[<key>][max]=`
     * must not `400`). A non-array value is a no-op in both handlers, so there is nothing
     * to validate.
     *
     * @return array<string, mixed>
     */
    private function rangeMembers(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }

        $members = [];
        foreach (['min', 'max'] as $key) {
            if (!\array_key_exists($key, $value)) {
                continue;
            }

            /** @var mixed $bound */
            $bound = $value[$key];
            if ($bound === null || $bound === '') {
                continue;
            }

            $members[$key] = $bound;
        }

        return $members;
    }

    /**
     * One message per failing bound of a {@see Range}: for a
     * {@see \haddowg\JsonApi\Resource\Filter\DateRange}, core's message for a bound
     * that is not the date the range takes, checked first because its shape `Pattern` is
     * lenient on the calendar and says nothing a client can act on; otherwise the first
     * constraint that rejects the bound.
     *
     * @param list<Constraint> $constraints
     *
     * @return list<string|DateMessage>
     */
    private function boundMessages(Range $filter, mixed $value, array $constraints): array
    {
        $messages = [];
        foreach ($this->rangeMembers($value) as $name => $bound) {
            if ($filter instanceof DateRange) {
                $invalid = $filter->invalidBound($bound, $name);
                if ($invalid !== null) {
                    $messages[] = $invalid;

                    continue;
                }
            }

            foreach ($this->validator->validate($bound, $constraints) as $violation) {
                $messages[] = (string) $violation->getMessage();

                break;
            }
        }

        return $messages;
    }

    /**
     * The delimiter an `IN`-style filter splits its value on (`','` by default), or
     * `null` for a single-value filter. Resolved from the filter's public
     * `delimiter` property — present only on the set-valued filters
     * ({@see \haddowg\JsonApi\Resource\Filter\WhereIn} et al.) — so a single-value
     * filter never gets its scalar split.
     */
    private function delimiterFor(FilterInterface $filter): ?string
    {
        if (!\property_exists($filter, 'delimiter')) {
            return null;
        }

        /** @var mixed $delimiter */
        $delimiter = $filter->delimiter;

        return \is_string($delimiter) ? $delimiter : '';
    }
}
