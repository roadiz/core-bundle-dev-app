<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Model;

/**
 * Resolves the segments of a "parent/child" path of tree items (tags, folders), each found by its own name.
 */
final class LeafPath
{
    /**
     * @template T of object
     *
     * @param list<string>         $names
     * @param callable(string): ?T $find
     *
     * @return array{?T, list<string>} the deepest existing item of the path, and the names to create under it
     */
    public static function resolve(array $names, callable $find): array
    {
        for ($i = \count($names) - 1; $i >= 0; --$i) {
            $item = $find($names[$i]);
            if (null !== $item) {
                return [$item, \array_slice($names, $i + 1)];
            }
        }

        return [null, $names];
    }
}
