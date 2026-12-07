<?php

use Leaf\Db;

test('connects to sqlite and reports the table exists', function () {
    $db = testDb();

    expect($db->tableExists('users'))->toBeTrue();
    expect($db->tableExists('ghosts'))->toBeFalse();
});

test('select fetches all rows', function () {
    $users = testDb()->select('users')->all();

    expect($users)->toHaveCount(3);
    expect($users[0]['name'])->toBe('Mika');
});

test('where filters rows with bound values', function () {
    $admins = testDb()->select('users')->where('role', 'admin')->all();

    expect($admins)->toHaveCount(1);
    expect($admins[0]['name'])->toBe('Mika');
});

test('where accepts an array of conditions', function () {
    $result = testDb()->select('users')->where(['name' => 'Darko', 'role' => 'member'])->all();

    expect($result)->toHaveCount(1);
    expect($result[0]['email'])->toBe('darko@leafphp.dev');
});

test('where with comparators and orWhere combine correctly', function () {
    $db = testDb();
    $result = $db->select('users')->where('role', '=', 'admin')->orWhere('name', 'Ama')->all();

    expect(array_column($result, 'name'))->toBe(['Mika', 'Ama']);
});

test('where in, not in and between work with bindings', function () {
    $db = testDb();

    expect($db->select('users')->where('name', 'in', ['Mika', 'Ama'])->all())->toHaveCount(2);
    expect($db->select('users')->where('name', 'not in', ['Mika'])->all())->toHaveCount(2);
    expect($db->select('users')->where('id', 'between', [2, 3])->all())->toHaveCount(2);
});

test('find, first and last fetch single rows', function () {
    $db = testDb();

    expect($db->select('users')->first()['name'])->toBe('Mika');
    expect($db->select('users')->last()['name'])->toBe('Ama');
    expect($db->select('users')->find(2)['name'])->toBe('Darko');
});

test('first and last keep an orderBy already on the query', function () {
    $db = testDb();

    expect($db->select('users')->orderBy('name', 'asc')->first()['name'])->toBe('Ama');
    expect($db->select('users')->orderBy('id', 'desc')->first()['name'])->toBe('Ama');
    expect($db->select('users')->orderBy('name', 'asc')->last()['name'])->toBe('Mika');

    // ORDER BY role ASC, name ASC => Mika, Ama, Darko
    expect($db->select('users')->orderBy('name', 'asc')->orderBy('role', 'asc')->last()['name'])->toBe('Darko');
});

test('first replaces an existing limit and keeps the offset', function () {
    $db = testDb();

    expect($db->select('users')->limit(2)->first()['name'])->toBe('Mika');
    expect($db->select('users')->limit(2)->offset(1)->first()['name'])->toBe('Darko');
    expect($db->select('users')->limit(5)->last()['name'])->toBe('Ama');
});

test('first and last work on tables without an id column', function () {
    $db = testDb();
    $db->query('CREATE TABLE user_roles (user_id INTEGER NOT NULL, role TEXT NOT NULL)')->execute();
    $db->query("INSERT INTO user_roles (user_id, role) VALUES (2, 'editor'), (1, 'owner')")->execute();

    expect($db->select('user_roles')->first())->toHaveKey('user_id');
    expect($db->select('user_roles')->first('user_id')['role'])->toBe('owner');
    expect($db->select('user_roles')->last('user_id')['role'])->toBe('editor');
    expect($db->select('user_roles')->orderBy('role', 'asc')->last()['role'])->toBe('owner');

    expect(fn () => $db->select('user_roles')->last())
        ->toThrow(\LogicException::class, 'last() needs an orderBy() or an id column');

    // the failed last() must not leave its query behind for the next one
    expect($db->select('users')->first()['name'])->toBe('Mika');
});

test('first works on raw queries and joins', function () {
    $db = testDb();

    expect($db->query('SELECT 1 AS one')->first())->toBe(['one' => 1]);

    $post = $db
        ->query('SELECT users.name, posts.title FROM posts JOIN users ON users.id = posts.user_id ORDER BY posts.id DESC')
        ->first();

    expect($post)->toBe(['name' => 'Darko', 'title' => 'My first post']);

    // both tables have an id column, so no implicit ORDER BY id is added
    expect($db->select('posts JOIN users ON users.id = posts.user_id', 'posts.title')->first())->toHaveKey('title');
});

test('fetching a missing row returns an empty result instead of crashing', function () {
    $db = testDb();

    $missing = $db->select('users')->where('name', 'Nobody')->hidden('email')->first();

    expect($missing)->toBeFalse();
});

test('orderBy accepts a PHP 8.6 SortDirection', function () {
    $db = testDb();

    $ascending = $db->select('users')->orderBy('name', \SortDirection::Ascending)->all();
    $descending = $db->select('users')->orderBy('name', \SortDirection::Descending)->all();

    expect(array_column($ascending, 'name'))->toBe(['Ama', 'Darko', 'Mika']);
    expect(array_column($descending, 'name'))->toBe(['Mika', 'Darko', 'Ama']);
})->skip(!enum_exists('SortDirection'), 'SortDirection needs PHP 8.6');

test('orderBy, limit and offset shape the result set', function () {
    $db = testDb();

    $names = array_column($db->select('users')->orderBy('name', 'asc')->all(), 'name');
    expect($names)->toBe(['Ama', 'Darko', 'Mika']);

    $paged = $db->select('users')->orderBy('id', 'asc')->limit(1)->offset(1)->all();
    expect($paged)->toHaveCount(1);
    expect($paged[0]['name'])->toBe('Darko');
});

test('insert adds rows and lastInsertId reports them', function () {
    $db = testDb();

    $db->insert('users')->params(['name' => 'Kofi', 'email' => 'kofi@leafphp.dev'])->execute();

    expect((int) $db->lastInsertId())->toBe(4);
    expect($db->select('users')->all())->toHaveCount(4);
});

test('update modifies matching rows and delete removes them', function () {
    $db = testDb();

    $db->update('users')->params(['role' => 'editor'])->where('name', 'Darko')->execute();
    expect($db->select('users')->where('name', 'Darko')->first()['role'])->toBe('editor');

    $db->delete('users')->where('name', 'Darko')->execute();
    expect($db->select('users')->all())->toHaveCount(2);
});

test('unique blocks duplicate inserts and reports errors', function () {
    $db = testDb();

    $result = $db->insert('users')
        ->params(['name' => 'Mika2', 'email' => 'mika@leafphp.dev'])
        ->unique('email')
        ->execute();

    expect($result)->toBeNull();
    expect($db->errors())->toHaveKey('email');
    expect($db->select('users')->all())->toHaveCount(3);
});

test('hidden removes fields and add appends fields to results', function () {
    $db = testDb();

    $user = $db->select('users')->where('name', 'Mika')->hidden('email')->first();
    expect($user)->not->toHaveKey('email');

    $user = $db->select('users')->where('name', 'Mika')->add('greeting', 'hello')->first();
    expect($user['greeting'])->toBe('hello');
});

test('search finds rows by partial match', function () {
    $db = testDb();

    $results = $db->table('users')->search('name', 'ik');

    expect($results)->toHaveCount(1);
    expect($results[0]['name'])->toBe('Mika');
});

test('with eager-loads related rows both ways', function () {
    $db = testDb();

    $post = $db->select('posts')->where('id', 1)->with('users', 'user_id')->first();
    expect($post['user']['name'])->toBe('Mika');

    $user = $db->select('users')->where('id', 1)->with('posts')->first();
    expect($user['posts'])->toHaveCount(2);
});

test('transactions commit on success and roll back on failure', function () {
    $db = testDb();

    $ok = $db->transaction(function ($db) {
        $db->insert('users')->params(['name' => 'Kojo', 'email' => 'kojo@leafphp.dev'])->execute();
    });

    expect($ok)->toBeTrue();
    expect($db->select('users')->all())->toHaveCount(4);

    $failed = $db->transaction(function ($db) {
        $db->insert('users')->params(['name' => 'Yaa', 'email' => 'yaa@leafphp.dev'])->execute();
        throw new Exception('something exploded');
    });

    expect($failed)->toBeFalse();
    expect($db->errors())->toHaveKey('transaction');
    expect($db->select('users')->all())->toHaveCount(4);
});

test('addConnections registers named connections and use() switches between them', function () {
    $db = new Db();

    $db->addConnections([
        'main' => ['dbtype' => 'sqlite', 'dbname' => ':memory:'],
        'analytics' => ['dbtype' => 'sqlite', 'dbname' => ':memory:'],
    ], 'main');

    $db->query('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)')->execute();
    $db->insert('items')->params(['name' => 'on default'])->execute();

    $db->use('analytics');
    $db->query('CREATE TABLE events (id INTEGER PRIMARY KEY, label TEXT)')->execute();
    $db->insert('events')->params(['label' => 'on analytics'])->execute();

    expect($db->use('analytics')->select('events')->all())->toHaveCount(1);
    expect($db->use(null)->select('items')->all())->toHaveCount(1);
});

test('raw queries with bind execute safely', function () {
    $db = testDb();

    $result = $db->query('SELECT * FROM users WHERE name = ?')->bind('Mika')->fetchAssoc();

    expect($result['email'])->toBe('mika@leafphp.dev');
});

test('sql injection through values is neutralised by bindings', function () {
    $db = testDb();

    $sneaky = "' OR '1'='1";
    $result = $db->select('users')->where('name', $sneaky)->all();

    expect($result)->toHaveCount(0);
    expect($db->select('users')->all())->toHaveCount(3);
});

test('unique check is safe against malicious values', function () {
    $db = testDb();

    // a value crafted to escape the old string-interpolated unique check
    $db->insert('users')
        ->params(['name' => 'Evil', 'email' => "x' OR '1'='1"])
        ->unique('email')
        ->execute();

    expect($db->select('users')->all())->toHaveCount(4);
});

test('a connection resolver supplies the PDO lazily', function () {
    $resolverRuns = 0;
    $sharedPdo = new PDO('sqlite::memory:');

    $db = new Db();
    $db->connectionResolver(function () use (&$resolverRuns, $sharedPdo) {
        $resolverRuns++;

        return $sharedPdo;
    });

    // registering must not connect — that's the whole point
    expect($resolverRuns)->toBe(0);

    // first use runs the resolver, later uses reuse the PDO
    expect($db->connection())->toBe($sharedPdo);
    expect($db->connection())->toBe($sharedPdo);
    expect($resolverRuns)->toBe(1);
});

test('a resolver beats deferred config so borrowed connections win', function () {
    $sharedPdo = new PDO('sqlite::memory:');
    $sharedPdo->exec('CREATE TABLE markers (name TEXT)');
    $sharedPdo->exec("INSERT INTO markers VALUES ('from-resolver')");

    $db = new Db();
    $db->connect(['dbtype' => 'sqlite', 'dbname' => ':memory:']); // deferred config
    $db->connectionResolver(fn () => $sharedPdo);

    // queries must land on the resolver's PDO, not a fresh :memory: db —
    // this is what keeps auth and Eloquent on one sqlite connection
    $row = $db->query('SELECT name FROM markers')->fetchObj();

    expect($row->name)->toBe('from-resolver');
});

test('count() counts SELECT results on sqlite', function () {
    // PDO rowCount() returns 0 for SELECTs on sqlite — an agent shipped a
    // feed permanently reading "0 comments" off this
    $db = testDb();

    expect($db->select('users')->count())->toBe(3)
        ->and($db->select('users')->where('role', 'admin')->count())->toBe(1)
        ->and($db->select('users')->where('role', 'nobody')->count())->toBe(0)
        // ordered and limited queries count inside the derived table too
        ->and($db->select('users')->orderBy('name')->count())->toBe(3)
        ->and($db->select('users')->orderBy('name')->limit(2)->count())->toBe(2);
});

test('hidden removes fields whose value is null', function () {
    // https://github.com/leafsphp/db/issues/42
    $db = testDb();
    $db->query('CREATE TABLE tokens (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT NOT NULL,
        reset_token TEXT NULL
    )')->execute();
    $db->insert('tokens')->params(['email' => 'mika@leafphp.dev', 'reset_token' => null])->execute();
    $db->insert('tokens')->params(['email' => 'jane@leafphp.dev', 'reset_token' => null])->execute();

    $row = $db->select('tokens')->where('email', 'mika@leafphp.dev')->hidden('reset_token')->first();
    expect($row)->not->toHaveKey('reset_token')
        ->and($row)->toHaveKey('email');

    $rows = $db->select('tokens')->hidden('reset_token')->all();
    expect($rows)->toHaveCount(2);
    foreach ($rows as $r) {
        expect($r)->not->toHaveKey('reset_token');
    }
});

test('resetRequestState rolls back a transaction the request never committed', function () {
    $db = testDb();

    $db->beginTransaction();
    $db->insert('users')->params(['name' => 'Ghost', 'email' => 'ghost@leafphp.dev'])->execute();

    $db->resetRequestState();

    expect($db->connection()->inTransaction())->toBeFalse()
        ->and($db->select('users')->where('name', 'Ghost')->all())->toBe([]);
});

test('resetRequestState forgets a query that was built but never run', function () {
    $db = testDb();

    $db->select('users')->where('role', 'admin')->with('posts')->hidden('email');
    $db->resetRequestState();

    $members = $db->select('users')->where('role', 'member')->all();

    expect($members)->toHaveCount(2)
        ->and($members[0])->toHaveKey('email')
        ->and($members[0])->not->toHaveKey('posts');
});

test('a failed query does not hand its bindings to the next one', function () {
    $db = testDb();

    try {
        $db->select('no_such_table')->where('role', 'admin')->all();
    } catch (\PDOException $e) {
        // expected
    }

    expect($db->select('users')->where('role', 'member')->all())->toHaveCount(2);
});

test('transaction() rolls back and rethrows when the callback throws an Error', function () {
    $db = testDb();

    $run = function () use ($db) {
        $db->transaction(function ($db) {
            $db->insert('users')->params(['name' => 'Ghost', 'email' => 'ghost@leafphp.dev'])->execute();

            throw new \Error('request ended early');
        });
    };

    expect($run)->toThrow(\Error::class, 'request ended early');
    expect($db->connection()->inTransaction())->toBeFalse()
        ->and($db->select('users')->where('name', 'Ghost')->all())->toBe([]);
});

test('a query reconnects once when the server has dropped the connection', function () {
    $dropped = new class ('sqlite::memory:') extends \PDO {
        public function prepare(string $query, array $options = []): \PDOStatement|false
        {
            throw new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        }
    };

    $resolved = 0;
    $db = new Db();
    $db->connectionResolver(function () use (&$resolved, $dropped) {
        $resolved++;

        if ($resolved === 1) {
            return $dropped;
        }

        return testDb()->connection();
    });

    expect($db->select('users')->where('role', 'member')->all())->toHaveCount(2)
        ->and($resolved)->toBe(2);
});

test('a dropped connection inside a transaction is not retried', function () {
    $dropped = new class ('sqlite::memory:') extends \PDO {
        public function prepare(string $query, array $options = []): \PDOStatement|false
        {
            throw new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        }
    };

    $db = new Db();
    $db->connection($dropped);
    $db->beginTransaction();

    $query = function () use ($db) {
        $db->select('users')->where('role', 'member')->all();
    };

    expect($query)->toThrow(\PDOException::class, 'gone away');
});
