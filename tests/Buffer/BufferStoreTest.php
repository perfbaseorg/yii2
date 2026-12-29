<?php

declare(strict_types=1);

namespace Perfbase\Yii2\Tests\Buffer;

use Perfbase\Yii2\Buffer\FileBuffer;
use Perfbase\Yii2\Buffer\DatabaseBuffer;
use Perfbase\Yii2\console\PerfbaseController;
use Perfbase\Yii2\Tests\Fixtures\BrokenCache;
use Perfbase\Yii2\Tests\Fixtures\ShortWriteBuffer;
use Yii;
use yii\db\Connection;

require_once __DIR__ . '/BufferTestCase.php';

class BufferStoreTest extends BufferTestCase
{
    /** @dataProvider stores */
    public function testFinishedTraceIsStoredAndNotSent(string $mode): void
    {
        $this->bootMode($mode);
        $this->command('firstCall');

        self::assertSame([], $this->sdkHttp->bodies);
        self::assertSame([], $this->extension->calls);

        $traces = $this->waiting();
        self::assertCount(1, $traces);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $traces[0]['id']);
        self::assertSame(1, $traces[0]['w']);
        self::assertSame('1.0.0', $traces[0]['v']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $traces[0]['t']);

        $data = json_decode($traces[0]['payload'], true);
        self::assertSame(['firstCall'], $data['calls']);
        self::assertSame('0', $data['attributes']['feature_flags']);
        self::assertSame('test/index', $data['attributes']['action']);
        // A file also holds the header line.
        self::assertGreaterThanOrEqual(strlen($traces[0]['payload']), $this->buffer()->bytes());
    }

    /** @dataProvider stores */
    public function testWebRequestIsStoredOnlyForTheProfiledStatuses(string $mode): void
    {
        $this->boot(['mode' => $mode], [], [], 'web');
        if ($mode === 'database') {
            $this->createTable();
        }

        $this->request('found');
        $this->request('missing', 404);

        $traces = $this->waiting();
        self::assertCount(1, $traces);
        self::assertStringContainsString('found', $traces[0]['payload']);
        self::assertSame([], $this->extension->calls);
        self::assertSame([], $this->sdkHttp->bodies);
    }

    /** @dataProvider modes */
    public function testSecondCommandHoldsNothingOfTheFirst(string $mode): void
    {
        $this->bootMode($mode);
        $this->command('firstCall', new \RuntimeException('boom'));
        $this->command('secondCall');

        $second = json_decode(
            $mode === 'sync' ? $this->sdkHttp->bodies[1] : $this->waiting()[1]['payload'],
            true
        );

        self::assertSame(['secondCall'], $second['calls']);
        self::assertArrayNotHasKey('exception', $second['attributes']);
        self::assertSame([], $this->extension->calls);
    }

    /** @dataProvider modes */
    public function testPersonalDataOfAnExceptionIsInNoTraceAndNoLog(string $mode): void
    {
        $this->bootMode($mode);

        $this->command('call', new \RuntimeException('No account for markerA1@example.test, token tok_markerB2abc'));

        $stored = $mode === 'sync' ? $this->sdkHttp->bodies[0] : $this->waiting()[0]['payload'];
        self::assertStringContainsString('RuntimeException', $stored);
        foreach ([$stored, $this->allLogs()] as $text) {
            self::assertStringNotContainsString('markerA1', $text);
            self::assertStringNotContainsString('markerB2', $text);
        }
    }

    public function testStorageThatFailsNeitherBreaksTheAppNorLogsTheTrace(): void
    {
        $this->boot(['mode' => 'database']); // no table

        $this->command('markerC3Call');

        self::assertCount(1, $this->logs(), implode("\n", $this->logs()));
        self::assertStringContainsString('trace could not be stored (yii\db\Exception)', $this->logs()[0]);
        self::assertStringNotContainsString('markerC3', $this->allLogs());
        self::assertStringNotContainsString(substr(base64_encode('{"calls":["markerC3Call"'), 0, 20), $this->allLogs());
        self::assertSame([], $this->extension->calls);
    }

    public function testQueryLogsAndProfilesHoldNoTrace(): void
    {
        $this->bootMode('database');

        $this->command('markerD4Call');

        self::assertSame(1, $this->buffer()->count());
        self::assertStringNotContainsString(substr(base64_encode('{"calls":["markerD4Call"'), 0, 20), $this->allLogs());
        /** @var Connection $db */
        $db = $this->app()->get('db');
        self::assertTrue($db->enableLogging);
        self::assertTrue($db->enableProfiling);
    }

    public function testStoringIsOneInsertWhileTheSizeIsCached(): void
    {
        $this->bootMode('database');
        $this->command('one');
        /** @var Connection $db */
        $db = $this->app()->get('db');
        $db->enableProfiling = false;
        // The insert itself is not logged: count what the database ran.
        $logger = Yii::getLogger();
        $seen = count($logger->messages);
        $before = (int) $db->createCommand('SELECT total_changes()')->queryScalar();

        $this->command('two');

        $after = (int) $db->createCommand('SELECT total_changes()')->queryScalar();
        self::assertSame(1, $after - $before);
        $queries = [];
        foreach (array_slice($logger->messages, $seen) as $message) {
            if (strpos((string) $message[2], 'yii\\db\\Command::') === 0 && strpos((string) $message[0], 'total_changes') === false) {
                $queries[] = $message[0];
            }
        }
        self::assertSame([], $queries, 'No other query than the insert, which is not logged.');
    }

    public function testTraceIsStoredInsideAnOpenTransaction(): void
    {
        $this->bootMode('database');
        /** @var Connection $db */
        $db = $this->app()->get('db');

        $db->transaction(function () use ($db): void {
            $this->command('call');
            self::assertNotNull($db->getTransaction());
        });

        self::assertSame(1, $this->buffer()->count());
        self::assertNull($db->getTransaction());
    }

    public function testRolledBackTransactionTakesItsTraceWithIt(): void
    {
        $this->bootMode('database');
        /** @var Connection $db */
        $db = $this->app()->get('db');

        $transaction = $db->beginTransaction();
        $this->command('call');
        $transaction->rollBack();

        self::assertSame(0, $this->buffer()->count());
    }

    public function testAReplicaIsNeverReadFrom(): void
    {
        // A replica that has the table and never a row.
        $this->boot(['mode' => 'database']);
        $this->createTable();
        /** @var Connection $db */
        $db = $this->app()->get('db');
        $db->close();
        copy($this->directory . '/buffer.sqlite', $this->directory . '/replica.sqlite');
        $db->slaves = [['dsn' => 'sqlite:' . $this->directory . '/replica.sqlite']];
        $db->slaveConfig = ['class' => Connection::class];

        $this->command('call');

        self::assertSame(1, $this->buffer()->count());
        self::assertGreaterThan(0, $this->buffer()->bytes());
        self::assertCount(1, $this->waiting());
    }

    /** @dataProvider stores */
    public function testFullBufferDropsTheTraceAndLogsOnce(string $mode): void
    {
        $this->boot(['mode' => $mode, 'max_megabytes' => 0.00001]);
        if ($mode === 'database') {
            $this->createTable();
        }

        $this->command('one');
        $this->command('two');

        self::assertSame(0, $this->buffer()->count());
        self::assertCount(1, $this->logs());
        self::assertStringContainsString('full', $this->logs()[0]);
    }

    /** @dataProvider stores */
    public function testCacheThatIsDownDoesNotMatter(string $mode): void
    {
        $this->boot(['mode' => $mode], [], ['cache' => ['class' => BrokenCache::class]]);
        if ($mode === 'database') {
            $this->createTable();
        }

        $this->command('one');
        self::assertSame(1, $this->buffer()->count());
        self::assertSame([], $this->logs());
        $this->buffer()->renewCachedBytes();

        $this->component()->sending = ['mode' => $mode, 'max_megabytes' => 0.00001];
        $this->command('two');
        self::assertSame(1, $this->buffer()->count());
        self::assertStringContainsString('full', implode('', $this->logs()));
    }

    public function testAnApplicationWithoutACacheGetsOneOfTheBuffersOwn(): void
    {
        $this->boot(['mode' => 'file'], [], ['cache' => null]);

        $this->command('one');

        self::assertSame(1, $this->buffer()->count());
        self::assertDirectoryExists($this->directory . '/runtime/perfbase-cache');
    }

    public function testFilesAreInRuntimeAndReadableByTheirOwnerOnly(): void
    {
        $this->boot(['mode' => 'file']);
        $this->command('one');

        $path = $this->directory . '/runtime/perfbase';
        clearstatcache();
        self::assertSame($path, $this->buffer()->location());
        self::assertSame(0700, fileperms($path) & 0777);
        self::assertCount(1, $this->files());
        self::assertSame(0600, fileperms($this->files()[0]) & 0777);
        self::assertSame([], glob($path . '/*.tmp'));
        self::assertSame("*\n", file_get_contents($path . '/.gitignore'));
    }

    public function testAPathOfTheDevelopersOwnMayBeAnAlias(): void
    {
        $this->boot(['mode' => 'file', 'file' => ['path' => '@runtime/elsewhere/']]);
        $this->command('one');

        self::assertCount(1, glob($this->directory . '/runtime/elsewhere/*.trace') ?: []);
    }

    public function testServersSharingACacheEachCountTheirOwnFolder(): void
    {
        $this->bootMode('file');
        $first = function (string $folder) : FileBuffer {
            return new FileBuffer(['mode' => 'file', 'path' => $folder, 'max_megabytes' => 1]);
        };
        $full = $first($this->directory . '/first');
        $full->store(str_repeat('x', 1000000), '1.0.0', 1);
        $full->renewCachedBytes();

        $other = $first($this->directory . '/second');
        $other->store(str_repeat('y', 100000), '1.0.0', 1);
        self::assertSame(1, $other->count(), 'The other folder must not fill this one.');

        // Servers usually have the same path, so the host name has to tell them apart.
        $elsewhere = function (string $folder) : FileBuffer {
            return new class (['mode' => 'file', 'path' => $folder, 'max_megabytes' => 1]) extends FileBuffer {
                protected function host(): string
                {
                    return 'another-server';
                }
            };
        };
        // This server counted its empty folder; then another one, at the same path, counts a full one.
        $full->clear();
        $full->renewCachedBytes();
        $full->store(str_repeat('x', 1000000), '1.0.0', 1);
        $elsewhere($this->directory . '/first')->renewCachedBytes();
        $full->store(str_repeat('z', 100000), '1.0.0', 1);
        self::assertSame(2, $full->count(), 'Another server must not fill this one.');
    }

    public function testDiskThatFillsUpLeavesNoPartOfATrace(): void
    {
        $this->boot(['mode' => 'file']);
        $buffer = new ShortWriteBuffer($this->component()->getConfig()['sending']);

        $buffer->store('the payload', '1.0.0', 1);

        self::assertSame(0, $buffer->count());
        self::assertSame([], glob($this->directory . '/runtime/perfbase/*.tmp'));
        self::assertCount(1, $this->logs());
        // The package's own message reaches the log, not only its class.
        self::assertStringContainsString('Short write', implode('', $this->logs()));
    }

    /** Set PERFBASE_TEST_TINY_DIR to a folder on a very small file system. */
    public function testRealFullDisk(): void
    {
        $tiny = getenv('PERFBASE_TEST_TINY_DIR');
        if (!$tiny) {
            self::markTestSkipped('No small file system given.');
        }

        $this->boot(['mode' => 'file', 'file' => ['path' => $tiny . '/buffer']]);
        $this->buffer()->clear();
        for ($i = 0; $i < 40; $i++) {
            $this->command(str_repeat('x', 10000));
        }

        $stored = $this->buffer()->count();
        self::assertGreaterThan(0, $stored);
        self::assertLessThan(40, $stored);
        self::assertSame([], glob($tiny . '/buffer/*.tmp'));
        self::assertCount($stored, $this->waiting());
        self::assertNotEmpty($this->logs());
        $this->buffer()->clear();
    }

    public function testDebugRethrows(): void
    {
        $this->boot(['mode' => 'database'], ['debug' => true]); // no table

        $this->expectException(\yii\db\Exception::class);
        $this->command('one');
    }

    public function testSyncSendsAsBeforeAndTouchesNoStore(): void
    {
        $this->boot(['mode' => 'sync'], [], ['db' => ['class' => Connection::class, 'dsn' => 'sqlite:/nowhere/at/all']]);

        $this->command('firstCall');

        self::assertCount(1, $this->sdkHttp->bodies);
        self::assertNull($this->component()->getBuffer());
        self::assertSame([], $this->logs());
        self::assertDirectoryDoesNotExist($this->directory . '/runtime/perfbase');
    }

    public function testUnknownModeIsReportedOnceAndSendsAtOnce(): void
    {
        $this->boot(['mode' => 'carrier-pigeon']);

        $this->command('firstCall');
        $this->command('secondCall');

        self::assertCount(2, $this->sdkHttp->bodies);
        self::assertCount(1, $this->logs(), implode("\n", $this->logs()));
        self::assertStringContainsString('unknown sending mode', $this->logs()[0]);
    }

    public function testSettingsWithoutTheNewOnesKeepWorking(): void
    {
        // The component as configured before there was `sending`.
        $this->boot(null, ['class' => \Perfbase\Yii2\Tests\Fixtures\TestPerfbaseComponent::class]);
        /** @var \Perfbase\Yii2\PerfbaseComponent $component */
        $component = $this->app()->get('perfbase');
        self::assertNull($component->getBuffer());

        /** @var array<int, array<string, mixed>|null> $older */
        $older = [null, [], ['mode' => ''], ['mode' => null]];
        foreach ($older as $sending) {
            $component->sending = $sending;
            self::assertSame('sync', $component->getConfig()['sending']['mode']);
        }
        $this->command('call');
        self::assertCount(1, $this->sdkHttp->bodies);
        self::assertSame([], $this->logs());
    }

    public function testSettingsMayBePartialAndStrings(): void
    {
        $this->boot([
            'mode' => ' database ',
            'max_megabytes' => '5',
            'max_age_hours' => '0',
            'database' => ['table' => ''],
        ]);

        $sending = $this->component()->getConfig()['sending'];
        self::assertSame('database', $sending['mode']);
        self::assertSame(5.0, $sending['max_megabytes']);
        self::assertSame(24.0, $sending['max_age_hours']);
        self::assertSame('db', $sending['connection']);
        self::assertSame('{{%perfbase_traces}}', $sending['table']);
        self::assertSame('@runtime/perfbase', $sending['path']);
    }

    public function testConnectionAndTableCanBeChosen(): void
    {
        $other = ['class' => Connection::class, 'dsn' => 'sqlite:' . $this->directory . '/other.sqlite', 'tablePrefix' => 'app_'];
        $this->boot(['mode' => 'database', 'database' => ['connection' => 'traces', 'table' => '{{%waiting}}']], [], ['traces' => $other]);
        $this->createTable();

        $this->command('call');

        $buffer = $this->buffer();
        self::assertInstanceOf(DatabaseBuffer::class, $buffer);
        self::assertSame('app_waiting', $buffer->location());
        self::assertSame(1, (int) $buffer->db()->createCommand('SELECT COUNT(*) FROM app_waiting')->queryScalar());
    }

    /** @dataProvider stores */
    public function testOwnCommandsAreNeverProfiled(string $mode): void
    {
        // No setting can include them.
        $this->boot(['mode' => $mode], ['include' => ['console' => ['*']], 'exclude' => ['console' => []]]);
        if ($mode === 'database') {
            $this->createTable();
        }

        $this->command('call', null, 'perfbase/sync');
        $this->command('call', null, 'perfbase/clear');

        self::assertSame(0, $this->buffer()->count());
        self::assertSame([], $this->sdkHttp->bodies);
        $this->command('call');
        self::assertSame(1, $this->buffer()->count());
    }

    public function testCommandsAndMigrationAreRegisteredInTheConsole(): void
    {
        $app = $this->boot(['mode' => 'database']);
        self::assertSame(PerfbaseController::class, $app->controllerMap['perfbase']['class']);
        self::assertSame(['Perfbase\Yii2\migrations'], $app->controllerMap['migrate']['migrationNamespaces']);
        self::assertSame(dirname(__DIR__, 2) . '/src/migrations', Yii::getAlias('@Perfbase/Yii2/migrations'));

        foreach (['sync', 'file'] as $mode) {
            $app = $this->boot(['mode' => $mode]);
            self::assertSame('yii\console\controllers\MigrateController', $app->controllerMap['migrate']);
        }
    }

    public function testTheApplicationsOwnMigrateSettingsAreKept(): void
    {
        $this->boot(['mode' => 'database']);
        $app = new \yii\console\Application([
            'id' => 'own-migrate',
            'basePath' => dirname(__DIR__, 2),
            'runtimePath' => $this->directory . '/runtime',
            'bootstrap' => ['perfbase'],
            'controllerMap' => [
                'migrate' => ['class' => 'yii\console\controllers\MigrateController', 'migrationNamespaces' => ['app\migrations'], 'migrationTable' => 'history'],
                'perfbase' => 'app\commands\MineController',
            ],
            'components' => ['perfbase' => ['class' => \Perfbase\Yii2\PerfbaseComponent::class, 'sending' => ['mode' => 'database']]],
        ]);

        self::assertSame(['app\migrations', 'Perfbase\Yii2\migrations'], $app->controllerMap['migrate']['migrationNamespaces']);
        self::assertSame('history', $app->controllerMap['migrate']['migrationTable']);
        self::assertSame('app\commands\MineController', $app->controllerMap['perfbase']);
    }
}
