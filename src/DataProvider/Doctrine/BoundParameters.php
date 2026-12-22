<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\Query\Parameter;
use Doctrine\ORM\QueryBuilder;

/**
 * @internal
 */
final class BoundParameters
{
    /**
     * Unbinds every named parameter `$builder`'s DQL no longer references, such as one an
     * order expression bound before a count dropped the order. Doctrine refuses a query
     * carrying a parameter it doesn't use.
     */
    public static function keepUsed(QueryBuilder $builder): void
    {
        $dql = $builder->getDQL();
        /** @var ArrayCollection<int, Parameter> $kept */
        $kept = new ArrayCollection();
        foreach ($builder->getParameters() as $parameter) {
            $name = (string) $parameter->getName();
            if (\ctype_digit($name) || \preg_match('/:' . \preg_quote($name, '/') . '(?![A-Za-z0-9_])/', $dql) === 1) {
                $kept->add($parameter);
            }
        }

        if ($kept->count() !== $builder->getParameters()->count()) {
            $builder->setParameters($kept);
        }
    }
}
