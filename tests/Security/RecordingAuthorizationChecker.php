<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Security;

use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Grants the expressions it is given and records each one it is asked, with its subject.
 */
final class RecordingAuthorizationChecker implements AuthorizationCheckerInterface
{
    /**
     * @var list<array{0: string, 1: mixed}>
     */
    public array $asked = [];

    /**
     * @param list<string> $granted
     */
    public function __construct(private readonly array $granted) {}

    public function isGranted(mixed $attribute, mixed $subject = null, mixed ...$rest): bool
    {
        $expression = $attribute instanceof \Stringable ? (string) $attribute : '';
        $this->asked[] = [$expression, $subject];

        return \in_array($expression, $this->granted, true);
    }
}
