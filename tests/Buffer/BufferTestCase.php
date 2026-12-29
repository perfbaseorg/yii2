<?php

declare(strict_types=1);

namespace Perfbase\Yii2\Tests\Buffer;

use Perfbase\SDK\Config;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase;
use Perfbase\Yii2\Buffer\TraceBuffer;
use Perfbase\Yii2\PerfbaseComponent;
use Perfbase\Yii2\migrations\M261229000000CreatePerfbaseTraces;
use Perfbase\Yii2\Tests\Fixtures\BufferComponent;
use Perfbase\Yii2\Tests\Fixtures\CollectingExtension;
use Perfbase\Yii2\Tests\Fixtures\QueuedHttpClient;
use Perfbase\Yii2\Tests\Fixtures\TestConsoleController;
use Perfbase\Yii2\Tests\Fixtures\TestPerfbaseClientProvider;
use Perfbase\Yii2\Tests\Fixtures\TestWebController;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Yii;
use yii\base\Application;
use yii\console\Application as ConsoleApplication;
use yii\db\Connection;
use yii\log\Logger;
use yii\web\Application as WebApplication;

/**
 * A real Yii application with a buffer in a folder of its own.
 *
 * For MySQL and PostgreSQL set PERFBASE_TEST_MYSQL_HOST /
 * PERFBASE_TEST_PGSQL_HOST (database, user and password `perfbase`).
 */
abstract class BufferTestCase extends TestCase
{
    protected string $directory;
    protected string $ingest = '';
    protected int $port = 0;
    protected CollectingExtension $extension;
    protected QueuedHttpClient $sdkHttp;

    /** @var array<int, resource> */
    protected array $processes = [];

    private string $errorLog = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/perfbase-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/runtime', 0700, true);

        $this->errorLog = (string) ini_get('error_log');
        ini_set('error_log', $this->directory . '/error.log');

        $this->extension = new CollectingExtension();
        $this->sdkHttp = new QueuedHttpClient();
        $config = Config::fromArray(['api_key' => 'test-key']);
        TestPerfbaseClientProvider::$client = new Perfbase($config, $this->extension, new ApiClient($config, $this->sdkHttp));
        TestPerfbaseClientProvider::$sharedExtension = $this->extension;

        $this->resetStatics();
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            if (is_resource($process)) {
                proc_terminate($process, 9);
                proc_close($process);
            }
        }
        $this->processes = [];

        TestPerfbaseClientProvider::$client = null;
        TestPerfbaseClientProvider::$sharedExtension = null;
        $this->closeApplication();
        ini_set('error_log', $this->errorLog);
        self::remove($this->directory);
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function stores(): array
    {
        return ['database' => ['database'], 'file' => ['file']];
    }

    /** @return array<string, array{string}> */
    public static function modes(): array
    {
        return ['sync' => ['sync']] + self::stores();
    }

    /**
     * @param array<string, mixed>|null $sending The `sending` setting
     * @param array<string, mixed> $perfbase Other settings of the component
     * @param array<string, mixed> $components Other components
     */
    protected function boot(
        ?array $sending,
        array $perfbase = [],
        array $components = [],
        string $type = 'console'
    ): Application {
        $this->closeApplication();
        Yii::setLogger(new Logger(['flushInterval' => 100000]));

        $perfbase += [
            'class' => BufferComponent::class,
            'enabled' => true,
            'sample_rate' => 1.0,
            'api_key' => 'test-key',
            'sending' => $sending,
            'testUrl' => 'http://127.0.0.1:' . $this->port,
        ];
        // The package's own component has no such property.
        if ($perfbase['class'] !== BufferComponent::class) {
            unset($perfbase['testUrl']);
        }

        $config = [
            'id' => 'perfbase-buffer-test',
            'basePath' => dirname(__DIR__, 2),
            'runtimePath' => $this->directory . '/runtime',
            'bootstrap' => ['perfbase'],
            'controllerMap' => ['test' => TestConsoleController::class],
            'components' => $components + [
                'db' => ['class' => Connection::class, 'dsn' => 'sqlite:' . $this->directory . '/buffer.sqlite'],
                'cache' => ['class' => \yii\caching\ArrayCache::class],
                'perfbase' => $perfbase,
            ],
        ];

        if ($type === 'web') {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/site/index';
            $_SERVER['HTTP_HOST'] = 'example.com';
            unset($config['controllerMap']);
            $config['components']['request'] = ['cookieValidationKey' => 'test', 'scriptUrl' => '/index.php'];

            return new WebApplication($config);
        }

        return new ConsoleApplication($config);
    }

    /** Boot and create the table. */
    protected function bootMode(string $mode): Application
    {
        $app = $this->boot(['mode' => $mode]);
        if ($mode === 'database') {
            $this->createTable();
        }

        return $app;
    }

    protected function createTable(): void
    {
        $migration = new M261229000000CreatePerfbaseTraces(['compact' => true]);
        /** @var \yii\db\Connection $db */
        $db = $migration->db;
        $db->createCommand('DROP TABLE IF EXISTS ' . $db->quoteTableName($migration->table))->execute();
        $migration->up();
        $db->getSchema()->refresh();
    }

    protected function app(): Application
    {
        /** @var Application|null $app */
        $app = Yii::$app;
        self::assertNotNull($app);

        return $app;
    }

    protected function component(): PerfbaseComponent
    {
        /** @var PerfbaseComponent $component */
        $component = $this->app()->get('perfbase');

        return $component;
    }

    protected function buffer(): TraceBuffer
    {
        $buffer = $this->component()->getBuffer();
        self::assertNotNull($buffer);

        return $buffer;
    }

    /** One profiled console command, as the events of a run make it. */
    protected function command(string $call, ?\Throwable $exception = null, string $route = 'test/index'): void
    {
        /** @var ConsoleApplication $app */
        $app = Yii::$app;
        $app->getErrorHandler()->exception = null;
        $result = $app->createController($route);
        self::assertIsArray($result);
        [$controller, $action] = $result;
        $created = $controller->createAction($action);
        self::assertNotNull($created);
        $app->trigger(Application::EVENT_BEFORE_ACTION, new \yii\base\ActionEvent($created));
        $this->extension->call($call);
        Yii::configure($app->getErrorHandler(), ['exception' => $exception]);
        $app->trigger(Application::EVENT_AFTER_REQUEST);
        $app->getErrorHandler()->exception = null;
    }

    /** One profiled web request. */
    protected function request(string $call, int $status = 200): void
    {
        /** @var WebApplication $app */
        $app = Yii::$app;
        $controller = new TestWebController('site', $app);
        $action = $controller->createAction('index');
        self::assertNotNull($action);
        $app->getResponse()->setStatusCode($status);
        $app->trigger(Application::EVENT_BEFORE_ACTION, new \yii\base\ActionEvent($action));
        $this->extension->call($call);
        $app->trigger(Application::EVENT_AFTER_REQUEST);
    }

    /**
     * Everything waiting, oldest first, without keeping it claimed.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function waiting(): array
    {
        $buffer = $this->buffer();
        $traces = [];
        while (($batch = $buffer->claim('looking')) !== null) {
            $traces = array_merge($traces, $batch['traces']);
        }
        $buffer->release('looking');

        return $traces;
    }

    /**
     * What the package logged: through Yii and, for its older messages, error_log().
     *
     * @return array<int, string>
     */
    protected function logs(): array
    {
        $logs = [];
        foreach (Yii::getLogger()->messages as $message) {
            if ($message[2] === 'perfbase') {
                $logs[] = (string) $message[0];
            }
        }
        $file = $this->directory . '/error.log';

        $lines = is_file($file) ? (array) file($file, FILE_IGNORE_NEW_LINES) : [];

        return array_merge($logs, preg_grep('/Perfbase/', $lines) ?: []);
    }

    /** Every line any part of the app logged, query logs included. */
    protected function allLogs(): string
    {
        $text = implode("\n", $this->logs());
        foreach (Yii::getLogger()->messages as $message) {
            $text .= "\n" . print_r($message[0], true);
        }

        return $text;
    }

    protected function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }

    protected function startIngest(bool $keepBody = false): void
    {
        $this->ingest = $this->directory . '/ingest';
        if (!is_dir($this->ingest)) {
            mkdir($this->ingest, 0700, true);
        }
        $this->port = $this->freePort();

        $this->processes[] = $this->start(
            [PHP_BINARY, '-d', 'post_max_size=0', '-d', 'memory_limit=256M', '-S', "127.0.0.1:$this->port", __DIR__ . '/../Fixtures/ingest.php'],
            ['INGEST_DIR' => $this->ingest, 'INGEST_KEEP' => $keepBody ? '1' : ''],
            'ingest'
        );
        $this->waitFor(function (): bool {
            $socket = @fsockopen('127.0.0.1', $this->port);

            return $socket !== false && fclose($socket);
        });
    }

    /** @param array<string, mixed> $script */
    protected function answer(array $script): void
    {
        file_put_contents($this->ingest . '/script', json_encode($script));
    }

    /**
     * @param array<int, string> $command
     * @param array<string, string> $environment
     * @return resource
     */
    protected function start(array $command, array $environment, string $name)
    {
        $output = ['file', $this->directory . "/$name.log", 'a'];
        $process = proc_open(array_values($command), [1 => $output, 2 => $output], $pipes, null, $environment + getenv());
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start a process');
        }

        return $process;
    }

    /** @param resource $process */
    protected function finish($process): int
    {
        $code = -1;
        $this->waitFor(function () use ($process, &$code): bool {
            // A list of keys and values, so that static analysis on every PHP version agrees.
            $status = iterator_to_array(new \ArrayIterator((array) proc_get_status($process)));
            $code = (int) ($status['exitcode'] ?? -1);

            return empty($status['running']);
        });

        return $code;
    }

    protected function waitFor(callable $condition): void
    {
        $until = microtime(true) + 90;
        while (!$condition()) {
            if (microtime(true) > $until) {
                $logs = '';
                foreach (glob($this->directory . '/*.log') ?: [] as $log) {
                    $logs .= file_get_contents($log);
                }
                self::fail('Timed out. ' . substr($logs, -2000));
            }
            usleep(20000);
        }
    }

    /** @return array<int, array<string, mixed>> */
    protected function requests(): array
    {
        clearstatcache();
        $requests = [];
        foreach (glob($this->ingest . '/request-*.json') ?: [] as $file) {
            $request = json_decode((string) file_get_contents($file), true);
            if (is_array($request)) {
                $requests[] = $request;
            }
        }

        return $requests;
    }

    /** @return array<int, string> */
    protected function files(): array
    {
        clearstatcache();

        return glob($this->directory . '/runtime/perfbase/*.trace*') ?: [];
    }

    protected function resetStatics(): void
    {
        foreach (['unknownModeReported' => false, 'fullLoggedAt' => 0] as $name => $value) {
            $property = new \ReflectionProperty(TraceBuffer::class, $name);
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $property->setValue(null, $value);
        }
    }

    private function closeApplication(): void
    {
        if (Yii::$app === null) {
            return;
        }

        if (Yii::$app->has('db', true)) {
            /** @var Connection $db */
            $db = Yii::$app->get('db');
            $db->close();
        }
        Yii::$app->getErrorHandler()->unregister();
        (new \ReflectionClass(Yii::class))->setStaticPropertyValue('app', null);
    }

    private static function remove(string $path): void
    {
        if (is_dir($path)) {
            @chmod($path, 0700);
            foreach (array_diff((array) scandir($path), ['.', '..']) as $name) {
                self::remove($path . '/' . $name);
            }
            rmdir($path);
        } elseif (is_file($path)) {
            unlink($path);
        }
    }
}
