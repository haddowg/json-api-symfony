<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Security;

use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\SerializerResolverInterface;
use haddowg\JsonApiBundle\Server\ServerProvider;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\Lexer;
use Symfony\Component\ExpressionLanguage\Token;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Decides what of another type a response may show through a relation,
 * with the gates that type's own endpoints apply:
 *
 *  - a single related row (a to-one target) needs the type's read expression
 *    (`securityRead`, falling back to `security`) with the row as subject, the check
 *    `GET /{type}/{id}` makes;
 *  - a to-many needs the collection read expression (`securityList`, falling back to
 *    `security`) of every type it relates to, with no subject, the check `GET /{type}`
 *    makes. Its rows are never filtered one by one: which rows a list holds is the query's
 *    business.
 *
 * A relation that declares its own read permission replaces both for that relation
 * ({@see relationPermission()}); its data then shows under scoping alone.
 *
 * The gates are the ones the related type declares on the server the operation runs on: the
 * server named in the call, else the one {@see bind()} set, else
 * the default server.
 *
 * Answers are memoized per row, server and type, per server and type for a collection,
 * and per parent and relation for a permission, until the next {@see bind()} or
 * {@see forget()}.
 */
final class ReadableRows
{
    private ?SerializerResolverInterface $server = null;

    private string $serverName = ServerProvider::DEFAULT_SERVER;

    /**
     * @var \WeakMap<object, array<string, bool>>
     */
    private \WeakMap $memo;

    /**
     * @var array<string, bool>
     */
    private array $collections = [];

    /**
     * @var \WeakMap<object, array<string, bool|null>>
     */
    private \WeakMap $permissions;

    /**
     * @var array<string, bool>
     */
    private array $subjectless = [];

    public function __construct(
        private readonly ?AuthorizationCheckerInterface $authorizationChecker,
        private readonly ResourceSecurityRegistry $registry,
    ) {
        $this->memo = new \WeakMap();
        $this->permissions = new \WeakMap();
    }

    /**
     * Sets the server whose serializers type a polymorphic relation's rows and whose
     * gates apply, and drops every memoized answer.
     */
    public function bind(?SerializerResolverInterface $server, string $serverName = ServerProvider::DEFAULT_SERVER): void
    {
        $this->server = $server;
        $this->serverName = $serverName;
        $this->forget();
    }

    /**
     * Drops every memoized answer, so a row a write just changed is decided again.
     */
    public function forget(): void
    {
        $this->memo = new \WeakMap();
        $this->permissions = new \WeakMap();
        $this->collections = [];
        $this->subjectless = [];
    }

    /**
     * The read permission `$relation` declares on `$parent`, which
     * replaces the related type's own gates for that relation: `true` or `false`, or
     * `null` when it declares none. A string `security(read:)` is evaluated with the
     * parent as subject; a bool only documents the relation, so it allows.
     */
    public function relationPermission(object $parent, RelationInterface $relation): ?bool
    {
        $read = $relation->securityRead();
        if (!\is_string($read)) {
            return \is_bool($read) ? true : null;
        }

        $answers = $this->permissions[$parent] ?? [];
        $name = $relation->name();
        if (!\array_key_exists($name, $answers)) {
            $answers[$name] = $this->isGranted($read, $parent);
            $this->permissions[$parent] = $answers;
        }

        return $answers[$name];
    }

    /**
     * Whether any type `$relation` relates to declares a read expression, so its single
     * rows need checking at all.
     */
    public function guardsRows(RelationInterface $relation, ?string $serverName = null): bool
    {
        $serverName ??= $this->serverName;
        foreach ($relation->relatedTypes() as $type) {
            if (\is_string($this->registry->securityFor($type, $serverName)?->forRead())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the caller may see the single row `$row`, reached through `$relation`.
     * `$type` is the type the row renders as when the relation stores it, as an
     * identified `MorphTo` does, and otherwise the declared type whose serializer claims
     * the row decides.
     */
    public function allows(object $row, RelationInterface $relation, ?string $serverName = null, ?string $type = null): bool
    {
        $type = $type !== null && \in_array($type, $relation->relatedTypes(), true) ? $type : $this->typeOf($row, $relation);

        return $type === null || $this->allowsAs($row, $type, $serverName);
    }

    /**
     * Whether `$type` declares a read expression a single row is checked against.
     */
    public function guardsType(string $type, ?string $serverName = null): bool
    {
        return \is_string($this->registry->securityFor($type, $serverName ?? $this->serverName)?->forRead());
    }

    /**
     * Whether the caller may see the single row `$row` of `$type`, by that type's read
     * expression, as a row reached through a remote resource's relation is checked.
     */
    public function allowsAs(object $row, string $type, ?string $serverName = null): bool
    {
        $serverName ??= $this->serverName;
        $expression = $this->registry->securityFor($type, $serverName)?->forRead();
        if (!\is_string($expression)) {
            return true;
        }

        $key = $serverName . '|' . $type;
        $answers = $this->memo[$row] ?? [];
        if (!\array_key_exists($key, $answers)) {
            $answers[$key] = $this->isGranted($expression, $row);
            $this->memo[$row] = $answers;
        }

        return $answers[$key];
    }

    /**
     * The first type `$relation` relates to whose collection read gate refuses the
     * caller, or `null` when every one admits them. `$types` narrows the types asked
     * about, as a polymorphic hop naming one target does.
     *
     * @param list<string>|null $types
     */
    public function refusedCollectionType(RelationInterface $relation, ?string $serverName = null, ?array $types = null): ?string
    {
        $serverName ??= $this->serverName;

        return $this->firstRefused($this->registry->collectionGates($types ?? $relation->relatedTypes(), $serverName), $serverName);
    }

    /**
     * The first type whose collection read gate refuses the caller a related or
     * relationship read through `$relation`, or `null` when none does. Which gates apply
     * is {@see ResourceSecurityRegistry::relatedCollectionGates()}'s decision, which the
     * operation catalogue shares.
     */
    public function refusedRelatedRead(RelationInterface $relation, ?string $serverName = null): ?string
    {
        $serverName ??= $this->serverName;

        return $this->firstRefused($this->registry->relatedCollectionGates($relation, $serverName), $serverName);
    }

    /**
     * @param array<string, string> $gates collection read expressions keyed by type
     */
    private function firstRefused(array $gates, string $serverName): ?string
    {
        foreach ($gates as $type => $expression) {
            $key = $serverName . '|' . $type;
            $this->collections[$key] ??= $this->isGranted($expression, null);
            if (!$this->collections[$key]) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Whether a filter or sort that reaches through `$relation` is refused, because the
     * caller may not read what it holds for every parent at once. There is no row to
     * decide against, so only the rules that don't read one decide:
     *
     *  - a read permission the relation declares replaces the related types' gates, as it
     *    does at the relation's endpoints. A bool one allows, a string one that never
     *    reads `object` or `subject` is evaluated without a subject, and one that does is
     *    refused, since no single answer holds for every parent;
     *  - otherwise each related type's collection read gate, the check `GET /{type}`
     *    makes, and its single-row read gate when that never reads the row, refuse it.
     *
     * A read gate that reads the row is left to the type's query scope, as it is on the
     * type's own collection. `$types` narrows the related types asked about, as a
     * polymorphic hop naming one target does.
     *
     * @param list<string>|null $types
     */
    public function refusesThrough(RelationInterface $relation, ?string $serverName = null, ?array $types = null): bool
    {
        $serverName ??= $this->serverName;
        $read = $relation->securityRead();
        if (\is_bool($read)) {
            return false;
        }
        if (\is_string($read)) {
            return self::readsSubject($read) || !$this->granted($read);
        }

        if ($this->refusedCollectionType($relation, $serverName, $types) !== null) {
            return true;
        }

        foreach ($types ?? $relation->relatedTypes() as $type) {
            $expression = $this->registry->securityFor($type, $serverName)?->forRead();
            if (\is_string($expression) && !self::readsSubject($expression) && !$this->granted($expression)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$expression` reads the subject it is evaluated against, through the
     * `object` or `subject` variable.
     */
    public static function readsSubject(string $expression): bool
    {
        // Without the component the expression can't be evaluated either, and granted() says why.
        if (!\class_exists(Lexer::class)) {
            return false;
        }

        $stream = (new Lexer())->tokenize($expression);
        $previous = null;
        while (!$stream->isEOF()) {
            $token = $stream->current;
            if ($token->test(Token::NAME_TYPE) && \in_array($token->value, ['object', 'subject'], true)
                && !($previous?->test(Token::PUNCTUATION_TYPE, '.') ?? false) && !($previous?->test(Token::PUNCTUATION_TYPE, '?.') ?? false)) {
                return true;
            }
            $previous = $token;
            $stream->next();
        }

        return false;
    }

    /**
     * `$expression` evaluated without a subject, memoized until the next {@see forget()}.
     */
    private function granted(string $expression): bool
    {
        return $this->subjectless[$expression] ??= $this->isGranted($expression, null);
    }

    /**
     * The type `$row` renders as: the relation's only type, or for a polymorphic relation
     * the declared type whose serializer claims it. Null when none does, in which case
     * nothing can render the row anyway.
     */
    private function typeOf(object $row, RelationInterface $relation): ?string
    {
        $types = $relation->relatedTypes();
        if (\count($types) === 1) {
            return $types[0];
        }

        if ($this->server === null) {
            return null;
        }

        return $relation->resolveSerializer($row, $this->server)?->getType($row);
    }

    private function isGranted(string $expression, ?object $subject): bool
    {
        if ($this->authorizationChecker === null || !\class_exists(Expression::class)) {
            throw new \LogicException(\sprintf(
                'The JSON:API security expression "%s" cannot be evaluated: it needs symfony/security-core, '
                . 'symfony/expression-language and a configured firewall (the security.authorization_checker service).',
                $expression,
            ));
        }

        return $this->authorizationChecker->isGranted(new Expression($expression), $subject);
    }
}
