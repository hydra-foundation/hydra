<?php

declare(strict_types=1);

namespace Hydra\Database;

use InvalidArgumentException;

/**
 * Binding a list to `IN (…)`, which PDO cannot do with one `?`: the
 * placeholders for a list, and the list cut into pieces small enough to bind,
 * since every driver caps the parameters one statement takes (SQLite's
 * default is 999 before 3.32 and 32766 after; MySQL's is 65535).
 *
 *     foreach (Placeholders::chunks($ids) as $chunk) {
 *         $rows = $db->select('SELECT … WHERE id IN (' . Placeholders::list($chunk) . ')', $chunk);
 *     }
 *
 * The SQL still holds nothing but `?`, so every value is bound as before.
 */
final class Placeholders
{
    /** Small enough for any driver's limit with room for a statement's other parameters. */
    public const CHUNK = 500;

    /**
     * "?, ?, ?" for three values. An empty list has no answer that is right
     * everywhere (`IN ()` is a syntax error, and `IN (NULL)` matches nothing
     * where `NOT IN (NULL)` matches nothing too), so it is refused: decide
     * what no values means before you get here.
     *
     * @param array<array-key, scalar|null> $values
     */
    public static function list(array $values): string
    {
        if ($values === []) {
            throw new InvalidArgumentException('Placeholders::list() was given no values. An empty IN list is not valid SQL: return early, or skip the condition, when there is nothing to match.');
        }

        return implode(', ', array_fill(0, count($values), '?'));
    }

    /**
     * The distinct values, in order of first appearance, in pieces of at most
     * $size. No values is no pieces, so a loop over them does nothing.
     *
     * @template T of scalar|null
     * @param array<array-key, T> $values
     * @param positive-int $size
     * @return list<non-empty-list<T>>
     */
    public static function chunks(array $values, int $size = self::CHUNK): array
    {
        return array_chunk(array_values(array_unique($values, SORT_REGULAR)), $size);
    }
}
