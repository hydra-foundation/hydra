<?php

declare(strict_types=1);

namespace Hydra\Database\Tests\Unit;

use Hydra\Database\Placeholders;
use Hydra\Database\PdoConnection;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A list bound to IN (…): its placeholders, its pieces, and the two together
 * against a real statement.
 */
#[CoversClass(Placeholders::class)]
final class PlaceholdersTest extends TestCase
{
    public function test_one_placeholder_per_value(): void
    {
        $this->assertSame('?', Placeholders::list([7]));
        $this->assertSame('?, ?, ?', Placeholders::list(['a' => 1, 'b' => 2, 'c' => 3]));
    }

    public function test_an_empty_list_is_refused_with_what_to_do(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('return early');

        Placeholders::list([]);
    }

    public function test_chunks_are_distinct_in_order_and_no_larger_than_asked(): void
    {
        $this->assertSame([[3, 1], [2]], Placeholders::chunks([3, 1, 3, 2, 1], 2));
        $this->assertSame([['x', 'y']], Placeholders::chunks(['k' => 'x', 'j' => 'y']));
        $this->assertSame([], Placeholders::chunks([]));
        $this->assertCount(3, Placeholders::chunks(range(1, 1001)));
        $this->assertCount(Placeholders::CHUNK, Placeholders::chunks(range(1, 1001))[0]);
    }

    public function test_the_pieces_bind_against_a_real_statement(): void
    {
        $db = new PdoConnection(new PDO('sqlite::memory:'));
        $db->execute('CREATE TABLE t (id INTEGER PRIMARY KEY)');

        foreach (range(1, 1200) as $id) {
            $db->execute('INSERT INTO t (id) VALUES (?)', [$id]);
        }

        $found = [];

        foreach (Placeholders::chunks([...range(5, 1105), 99999]) as $chunk) {
            $rows = $db->select('SELECT id FROM t WHERE id IN (' . Placeholders::list($chunk) . ')', $chunk);
            array_push($found, ...array_column($rows, 'id'));
        }

        $this->assertCount(1101, $found);
    }
}
