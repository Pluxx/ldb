<?php

declare(strict_types=1);

namespace Ldb\Support;

/** Orders names so that each one comes after the names it depends on. */
final class DependencyOrder
{
    /**
     * Stable depth-first order; a cycle is cut where it closes, dependencies outside $names are ignored.
     * @param string[] $names
     * @param array<string,string[]> $dependencies name => names it needs first
     * @return string[]
     */
    public static function sort(array $names, array $dependencies): array
    {
        $known = array_flip($names);
        $out = [];
        $seen = [];
        $visit = function (string $name) use (&$visit, &$out, &$seen, $known, $dependencies): void {
            if (isset($seen[$name])) {
                return; // done, or in progress (a cycle)
            }
            $seen[$name] = true;
            foreach ($dependencies[$name] ?? [] as $dependency) {
                if (isset($known[$dependency])) {
                    $visit((string) $dependency);
                }
            }
            $out[] = $name;
        };
        foreach ($names as $name) {
            $visit((string) $name);
        }
        return $out;
    }
}
