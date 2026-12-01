<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Security;

use haddowg\JsonApi\Request\JsonApiRequest;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApiBundle\Action\ActionRegistry;
use haddowg\JsonApiBundle\Security\OperationSecurityFacts;
use haddowg\JsonApiBundle\Security\ReadableRows;
use haddowg\JsonApiBundle\Security\RelationAuthorizer;
use haddowg\JsonApiBundle\Security\ResourceSecurityRegistry;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Which to-many relations some caller can be refused the data of on a parent's document:
 * documented by {@see OperationSecurityFacts::canWithholdRelationData()} and decided at
 * runtime by {@see RelationAuthorizer::canReadRelationship()}. Where the document says no
 * caller can be refused, no caller is.
 */
#[CoversClass(OperationSecurityFacts::class)]
#[CoversClass(RelationAuthorizer::class)]
final class RelationDataWithholdingTest extends TestCase
{
    private const array CALLERS = [
        'nobody' => ['ROLE_ADMIN' => false, 'ROLE_USER' => false],
        'user' => ['ROLE_ADMIN' => false, 'ROLE_USER' => true],
        'admin' => ['ROLE_ADMIN' => true, 'ROLE_USER' => true],
    ];

    /**
     * @return iterable<string, array{string, string|bool|null, bool}>
     */
    public static function relations(): iterable
    {
        yield 'a list-gated related type' => ['vaults', null, true];
        yield 'a related type gating only its single rows' => ['safes', null, false];
        yield 'a related type with no gate' => ['ledgers', null, false];
        yield 'an expression read permission' => ['ledgers', "is_granted('ROLE_ADMIN')", true];
        yield 'a public read permission over a list-gated type' => ['vaults', false, false];
        yield 'a documented read permission over a list-gated type' => ['vaults', true, false];
    }

    #[Test]
    #[DataProvider('relations')]
    public function theDocumentAndTheRuntimeAgree(string $type, string|bool|null $read, bool $withholds): void
    {
        $relation = $this->relation($type, $read);
        $facts = new OperationSecurityFacts(new ActionRegistry(new ServiceLocator([]), []), $this->registry());

        self::assertSame($withholds, $facts->canWithholdRelationData('default', $relation));

        $refused = [];
        foreach (self::CALLERS as $caller => $roles) {
            $checker = $this->checker($roles);
            $authorizer = new RelationAuthorizer($checker, $this->registry(), new ReadableRows($checker, $this->registry()));
            if (!$authorizer->canReadRelationship(new \stdClass(), $relation, new JsonApiRequest(new ServerRequest('GET', '/parents/1')))) {
                $refused[] = $caller;
            }
        }

        self::assertSame($withholds, $refused !== [], 'refused: ' . \implode(', ', $refused));
    }

    /**
     * @param array<string, bool> $roles
     */
    private function checker(array $roles): AuthorizationCheckerInterface
    {
        return new class ($roles) implements AuthorizationCheckerInterface {
            /**
             * @param array<string, bool> $roles
             */
            public function __construct(private readonly array $roles) {}

            public function isGranted(mixed $attribute, mixed $subject = null, mixed $accessDecision = null): bool
            {
                $expression = $attribute instanceof Expression ? (string) $attribute : '';
                foreach ($this->roles as $role => $granted) {
                    if (\str_contains($expression, $role)) {
                        return $granted;
                    }
                }

                return true;
            }
        };
    }

    private function registry(): ResourceSecurityRegistry
    {
        return new ResourceSecurityRegistry([
            'vaults' => ['default' => "is_granted('ROLE_USER')", 'list' => "is_granted('ROLE_ADMIN')"],
            'safes' => ['read' => "is_granted('ROLE_ADMIN')"],
        ]);
    }

    private function relation(string $type, string|bool|null $read): RelationInterface
    {
        $relation = HasMany::make('targets', $type)->withData();
        if ($read !== null) {
            $relation->security(read: $read);
        }

        return $relation->build();
    }
}
