<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * Escapes text an attribute declares before it becomes a service argument. The
 * container resolves `%name%` in argument strings and array keys and turns `%%` into
 * `%`, so without this an example URL holding `%5Bnumber%5D` fails the build and
 * `100%%` comes out as `100%`.
 *
 * @internal
 */
final class LiteralArguments
{
    public static function escape(ParameterBagInterface $parameters, mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $parameters->escapeValue($value);
        }

        // escapeValue() leaves array keys alone, but the container resolves them too.
        $escaped = [];
        foreach ($value as $key => $item) {
            $escaped[\is_string($key) ? \str_replace('%', '%%', $key) : $key] = self::escape($parameters, $item);
        }

        return $escaped;
    }
}
