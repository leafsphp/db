<?php

use Leaf\Db;
use Leaf\Db\Builder;

// builder.test.php drives Builder directly and leaves its static bindings behind
beforeEach(function () {
    Builder::$bindings = [];
});

/**
 * Two Db instances on one sqlite file, the way an app ends up with one
 * for db() and another for auth(). Needs a real file: :memory: is private
 * to its connection, so the file lock never comes into play.
 */
function sharedSqliteFile(): string
{
    // an empty file is a valid sqlite database
    $file = tempnam(sys_get_temp_dir(), 'leaf-db-');
    register_shutdown_function(fn () => @unlink($file));

    $setup = new \PDO("sqlite:$file");
    $setup->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
    $setup->exec("INSERT INTO users (name) VALUES ('Mika'), ('Darko'), ('Ama')");
    $setup = null;

    return $file;
}

function sqliteDb(string $file, array $pdoOptions = []): Db
{
    $db = new Db();
    $db->connect([
        'dbtype' => 'sqlite',
        'dbname' => $file,
        'pdoOptions' => $pdoOptions,
    ]);

    return $db;
}

/**
 * A second connection that gives up on a locked file after one second,
 * so a leaked read lock fails the test instead of hanging it for 60s.
 */
function impatientWriter(string $file): Db
{
    $writer = sqliteDb($file);
    $writer->connection()->setAttribute(\PDO::ATTR_TIMEOUT, 1);

    return $writer;
}

dataset('single row reads', [
    'first()' => [fn (Db $db) => $db->select('users')->where('id', 1)->first()],
    'last()' => [fn (Db $db) => $db->select('users')->last()],
    'find()' => [fn (Db $db) => $db->select('users')->find(2)],
    'fetchAssoc()' => [fn (Db $db) => $db->select('users')->fetchAssoc()],
    'fetchObj()' => [fn (Db $db) => $db->select('users')->fetchObj()],
    'column()' => [fn (Db $db) => $db->select('users', 'name')->column()],
    'count()' => [fn (Db $db) => $db->select('users')->count()],
]);

test('a single row read does not keep the sqlite file locked for other connections', function (callable $read) {
    $file = sharedSqliteFile();
    $reader = sqliteDb($file);
    $writer = impatientWriter($file);

    expect($read($reader))->not->toBeEmpty();

    $writer->insert('users')->params(['name' => 'Kofi'])->execute();

    expect($writer->select('users')->all())->toHaveCount(4);
})->with('single row reads');

test('a write inside a transaction is not blocked by a single row read on another connection', function () {
    $file = sharedSqliteFile();
    $reader = sqliteDb($file);
    $writer = impatientWriter($file);

    $reader->select('users')->where('id', 1)->first();

    $done = $writer->transaction(function (Db $db) {
        $db->insert('users')->params(['name' => 'Kofi'])->execute();
        $db->update('users')->params(['name' => 'Michael'])->where('id', 1)->execute();
    });

    expect($writer->errors())->toBe([]);
    expect($done)->toBeTrue();
    expect($reader->select('users')->find(1)['name'])->toBe('Michael');
});

test('column() and count() return the same values after closing the cursor', function () {
    $db = sqliteDb(sharedSqliteFile());

    expect($db->select('users', 'name')->column())->toBe('Mika');
    expect($db->select('users')->count())->toBe(3);
    expect($db->select('users')->where('name', 'Nobody')->first())->toBeFalse();
});

test('pdoOptions passed in the connect config reach the PDO connection', function () {
    $db = sqliteDb(sharedSqliteFile(), [\PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_NUM]);

    expect($db->connection()->getAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE))->toBe(\PDO::FETCH_NUM);
});

test('pdoOptions passed as the connect argument reach the PDO connection', function () {
    $db = new Db();
    $db->connect('', sharedSqliteFile(), '', '', 'sqlite', [\PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_NUM]);

    expect($db->connection()->getAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE))->toBe(\PDO::FETCH_NUM);
});

test('pdoOptions passed to connectSync override the configured ones and keep the rest', function () {
    $db = new Db();
    $pdo = $db->connectSync(
        [
            'dbtype' => 'sqlite',
            'dbname' => sharedSqliteFile(),
            'pdoOptions' => [
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_NUM,
                \PDO::ATTR_CASE => \PDO::CASE_UPPER,
            ],
        ],
        '',
        'root',
        '',
        'sqlite',
        [\PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_OBJ]
    );

    expect($pdo->getAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE))->toBe(\PDO::FETCH_OBJ);
    expect($pdo->getAttribute(\PDO::ATTR_CASE))->toBe(\PDO::CASE_UPPER);
});

test('a pdo timeout from the config is applied to sqlite', function () {
    $file = sharedSqliteFile();
    $locker = new \PDO("sqlite:$file");
    $locker->exec('BEGIN EXCLUSIVE');

    $writer = sqliteDb($file, [\PDO::ATTR_TIMEOUT => 1]);
    $startedAt = microtime(true);

    try {
        $writer->insert('users')->params(['name' => 'Kofi'])->execute();
        $this->fail('the insert should have hit the lock');
    } catch (\PDOException $e) {
        expect($e->getMessage())->toContain('locked');
    } finally {
        $locker->exec('ROLLBACK');
    }

    expect(microtime(true) - $startedAt)->toBeLessThan(10);
});
