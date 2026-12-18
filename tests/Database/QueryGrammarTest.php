<?php

namespace DreamFactory\Core\Informix\Tests\Database;

use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Informix\Database\InformixConnection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Events\Dispatcher;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Informix queries name tables and columns with plain identifiers and bind values as parameters.
 */
class QueryGrammarTest extends TestCase
{
    private InformixConnection $connection;

    /** @var array<int, array{sql: string, bindings: array}> statements as sent, with placeholders */
    private array $statements = [];

    private string|false $errorLog = false;

    protected function setUp(): void
    {
        // request errors are also written to the PHP error log
        $this->errorLog = ini_set('error_log', '/dev/null');
        // Statements are compiled, or run in pretend mode; none reaches this connection's PDO.
        $this->connection = new InformixConnection(new PDO('sqlite::memory:'));
        $this->connection->setEventDispatcher($events = new Dispatcher());
        $events->listen(QueryExecuted::class, function (QueryExecuted $event) {
            $this->statements[] = ['sql' => $event->sql, 'bindings' => $event->bindings];
        });
    }

    protected function tearDown(): void
    {
        if (false !== $this->errorLog) {
            ini_set('error_log', $this->errorLog);
        }
    }

    public function testSelectUsesPlainIdentifiers(): void
    {
        $query = $this->connection->table('informix.orders')
            ->select(['id', 'orders.total', 'status as state', 'amt$', '_rev', 'Total2'])
            ->where('id', 5)
            ->whereIn('status', ['open', 'held'])
            ->orderBy('created_at', 'desc')
            ->take(10)
            ->skip(20);

        $this->assertSame(
            'select skip 20 first 10 id, orders.total, status as state, amt$, _rev, Total2 from informix.orders ' .
            'where id = ? and status in (?, ?) order by created_at desc',
            $query->toSql()
        );
        $this->assertSame([5, 'open', 'held'], $query->getBindings());
        $this->assertSame('select * from informix.orders', $this->connection->table('informix.orders')->toSql());
        $this->assertSame(
            'select orders.* from informix.orders',
            $this->connection->table('informix.orders')->select('orders.*')->toSql()
        );
    }

    public function testLettersOutsideAscii(): void
    {
        $names = ['Prénom', "Pre\u{0301}nom", 'straße', '名前', 'číslo_2'];
        $query = $this->connection->table('informix.kunden')->select($names)->where('straße', 'Hauptstraße');

        $this->assertSame(
            'select ' . implode(', ', $names) . ' from informix.kunden where straße = ?',
            $query->toSql()
        );
        $this->assertSame(['Hauptstraße'], $query->getBindings());
    }

    public function testWriteStatementsBindValues(): void
    {
        $this->connection->pretend(function (InformixConnection $connection) {
            $connection->table('informix.orders')->insert(['id' => 7, 'status' => 'open']);
            $connection->table('informix.orders')->where('id', 7)->update(['status' => "it's held"]);
            $connection->table('informix.orders')->where('id', 7)->delete();
            $connection->table('informix.orders')->count();
        });

        $this->assertSame([
            ['sql' => 'insert into informix.orders (id, status) values (?, ?)', 'bindings' => [7, 'open']],
            ['sql' => 'update informix.orders set status = ? where id = ?', 'bindings' => ["it's held", 7]],
            ['sql' => 'delete from informix.orders where id = ?', 'bindings' => [7]],
            ['sql' => 'select count(*) as aggregate from informix.orders', 'bindings' => []],
        ], $this->statements);
    }

    public static function namesOutsideIdentifierSyntax(): array
    {
        return [
            'space'            => ['first name'],
            'words'            => ['status or total'],
            'no-break space'   => ["first\u{00A0}name"],
            'zero-width space' => ["first\u{200B}name"],
            'U+3000 space'     => ["first\u{3000}name"],
            'U+FF1B semicolon' => ["status\u{FF1B}"],
            'leading digit'    => ['9lives'],
            'leading dollar'   => ['$total'],
            'empty'            => [''],
            'double quotes'    => ['"status"'],
            'apostrophe'       => ["o'brien"],
            'parentheses'      => ['sum(total)'],
            'arithmetic'       => ['total*2'],
            'comparison'       => ['id=1'],
            'comma'            => ['id,status'],
            'semicolon'        => ['status;'],
            'double hyphen'    => ['note--x'],
            'trailing newline' => ["status\n"],
            'tab'              => ["status\tcode"],
            'brackets'         => ['[status]'],
            'colon'            => ['stores:orders'],
            'at sign'          => ['orders@server'],
        ];
    }

    #[DataProvider('namesOutsideIdentifierSyntax')]
    public function testNamesOutsideIdentifierSyntaxAreRefused(string $name): void
    {
        $statements = [
            'where'     => fn ($c) => $c->table('orders')->where($name, 5)->toSql(),
            'where in'  => fn ($c) => $c->table('orders')->whereIn($name, [1, 2])->toSql(),
            'select'    => fn ($c) => $c->table('orders')->select([$name])->toSql(),
            'alias'     => fn ($c) => $c->table('orders')->select(['id as ' . $name])->toSql(),
            'order by'  => fn ($c) => $c->table('orders')->orderBy($name)->toSql(),
            'group by'  => fn ($c) => $c->table('orders')->groupBy($name)->toSql(),
            'table'     => fn ($c) => $c->table($name)->toSql(),
            'owner'     => fn ($c) => $c->table($name . '.orders')->toSql(),
            'insert'    => fn ($c) => $c->table('orders')->insert([$name => 1]),
            'update'    => fn ($c) => $c->table('orders')->where('id', 1)->update([$name => 1]),
            'delete'    => fn ($c) => $c->table('orders')->where($name, 1)->delete(),
        ];

        foreach ($statements as $label => $statement) {
            $this->connection->pretend(function (InformixConnection $connection) use ($statement, $label) {
                try {
                    $statement($connection);
                    $this->fail("The $label statement accepted the name.");
                } catch (BadRequestException $ex) {
                    $this->assertSame(400, $ex->getStatusCode(), $label);
                    $this->assertStringStartsWith("Invalid identifier '", $ex->getMessage(), $label);
                }
            });
        }
        $this->assertSame([], $this->statements, 'No statement is sent.');
    }

    public function testRefusalMessage(): void
    {
        try {
            $this->connection->table('orders')->where('first name', 5)->toSql();
            $this->fail('The name was accepted.');
        } catch (BadRequestException $ex) {
            $this->assertSame(
                "Invalid identifier 'first name'. Informix identifiers start with a letter or underscore, " .
                'followed by letters, digits, underscores or dollar signs.',
                $ex->getMessage()
            );
        }

        try {
            $this->connection->table('orders')->where("na\xC3me", 5)->toSql();
            $this->fail('The name was accepted.');
        } catch (BadRequestException $ex) {
            $this->assertTrue(mb_check_encoding($ex->getMessage(), 'UTF-8'));
            $this->assertStringStartsWith("Invalid identifier 'na?me'.", $ex->getMessage());
        }

        try {
            $this->connection->table('orders')->where("status\r\nnote\\x", 5)->toSql();
            $this->fail('The name was accepted.');
        } catch (BadRequestException $ex) {
            $this->assertStringStartsWith('Invalid identifier \'status\r\nnote\\\\x\'.', $ex->getMessage());
            $this->assertStringNotContainsString("\n", $ex->getMessage());
        }
    }
}
