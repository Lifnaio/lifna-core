<?php

use App\Services\DatabaseDumper;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

// Needs a real MySQL server, which CI starts. Locally, set LIFNA_TEST_MYSQL_HOST to run these.
beforeEach(function (): void {
    if (! getenv('LIFNA_TEST_MYSQL_HOST')) {
        $this->markTestSkipped('LIFNA_TEST_MYSQL_HOST is not set.');
    }
    $this->mysql = [
        ...config('database.connections.mysql'),
        'url' => null,
        'host' => getenv('LIFNA_TEST_MYSQL_HOST'),
        'port' => getenv('LIFNA_TEST_MYSQL_PORT') ?: '3306',
        'database' => 'lifna_dumper_test',
        'username' => getenv('LIFNA_TEST_MYSQL_USERNAME') ?: 'root',
        'password' => getenv('LIFNA_TEST_MYSQL_PASSWORD') ?: '',
    ];
    $server = DB::build([...$this->mysql, 'database' => null]);
    $server->unprepared('DROP DATABASE IF EXISTS lifna_dumper_test; CREATE DATABASE lifna_dumper_test');
    $server->disconnect();
    $this->database = DB::build($this->mysql);
});

afterEach(function (): void {
    if (getenv('LIFNA_TEST_MYSQL_HOST')) {
        $this->database->unprepared('DROP DATABASE IF EXISTS lifna_dumper_test');
        $this->database->disconnect();
    }
});

function databaseDump(array $config): string
{
    $sql = '';
    app(DatabaseDumper::class)->dump($config, function (string $part) use (&$sql): void {
        $sql .= $part;
    });

    return $sql;
}

/** Runs every statement in turn, so an error in any of them is thrown. */
function importDump(Connection $database, string $sql): void
{
    $pdo = $database->getPdo();
    // Only emulated queries may hold more than one statement.
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
    $result = $pdo->query($sql);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    while ($result->nextRowset()) {
    }
}

test('a dump restores every value exactly', function (): void {
    $this->database->unprepared(<<<'SQL'
        CREATE TABLE `teams` (`id` bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `name` text, `odd``name` varchar(20) DEFAULT 'x');
        CREATE TABLE `awkward` (
            `id` int NOT NULL AUTO_INCREMENT PRIMARY KEY, `team_id` bigint unsigned,
            `raw` varbinary(300), `flags` bit(5), `settings` json, `price` decimal(20,6), `ratio` double,
            `total` decimal(21,6) GENERATED ALWAYS AS (`price` * 2) STORED, `half` double GENERATED ALWAYS AS (`ratio` / 2) VIRTUAL,
            `seen_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP, `size` enum('small','large'),
            FOREIGN KEY (`team_id`) REFERENCES `teams` (`id`)
        );
        SQL);
    $teams = $this->database->table('teams');
    $teams->insert(['name' => "It's \"quoted\" \\ back\\'slash;\n-- 日本 🎉\0\x1a", 'odd`name' => '']);
    $teams->insert(['name' => null, 'odd`name' => '007']);
    $this->database->statement("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
    $teams->insert(['id' => 0, 'name' => str_repeat('long ', 300000)]);
    $this->database->table('awkward')->insert([
        ['team_id' => 1, 'raw' => implode('', array_map(chr(...), range(0, 255))), 'flags' => DB::raw("b'10110'"), 'settings' => '{"a": "é\\"\\n", "b": [1.50, null]}',
            'price' => '12345678901234.567891', 'ratio' => 0.1 + 0.2, 'seen_at' => '2026-07-01 12:00:00', 'size' => 'large'],
        ['team_id' => null, 'raw' => '', 'flags' => null, 'settings' => null, 'price' => '-0.000001', 'ratio' => 1e-300, 'seen_at' => null, 'size' => null],
    ]);
    $contents = fn (): array => [
        $this->database->select('SELECT * FROM teams ORDER BY id'),
        $this->database->select('SELECT *, HEX(raw) AS raw_hex, flags + 0 AS flag_number FROM awkward ORDER BY id'),
        $this->database->select('SHOW CREATE TABLE awkward'),
        $this->database->select('SHOW CREATE TABLE teams'),
    ];
    $before = $contents();

    $sql = databaseDump($this->mysql);
    $this->database->unprepared('DROP TABLE awkward; DROP TABLE teams');
    importDump($this->database, $sql);

    expect($contents())->toEqual($before)
        ->and($sql)->toEndWith("-- Dump completed\n");
});

test('a database with more than tables is refused, not half backed up', function (): void {
    $this->database->unprepared('CREATE TABLE teams (id int); CREATE VIEW team_ids AS SELECT id FROM teams');

    expect(fn (): string => databaseDump($this->mysql))->toThrow(RuntimeException::class, 'view team_ids');
});

test("Lifna's own schema can be backed up and restored", function (): void {
    config(['database.connections.dumper' => $this->mysql]);
    $this->artisan('migrate', ['--database' => 'dumper', '--force' => true])->assertSuccessful();
    $tables = fn (): array => array_map(fn (object $row): string => (string) current((array) $row), $this->database->select('SHOW TABLES'));
    $before = $tables();
    $checksums = $this->database->select('CHECKSUM TABLE `' . implode('`,`', $before) . '`');

    $sql = databaseDump($this->mysql);
    $this->database->unprepared('DROP DATABASE lifna_dumper_test');
    importDump($this->database, $sql);

    expect(count($before))->toBeGreaterThan(20)
        ->and($tables())->toBe($before)
        ->and($this->database->select('CHECKSUM TABLE `' . implode('`,`', $before) . '`'))->toEqual($checksums);
    DB::purge('dumper');
});
