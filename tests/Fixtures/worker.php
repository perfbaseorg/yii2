<?php

/*
 * A second process for the tests: the console application of PERFBASE_WORKER
 * (JSON) running the command given as arguments, as `./yii` would.
 */

declare(strict_types=1);

require __DIR__ . '/../bootstrap.php';

$settings = json_decode((string) getenv('PERFBASE_WORKER'), true);

$app = new yii\console\Application([
    'id' => 'perfbase-worker',
    'basePath' => dirname(__DIR__, 2),
    'runtimePath' => $settings['directory'] . '/runtime',
    'bootstrap' => ['perfbase'],
    'components' => [
        'db' => $settings['db'],
        'cache' => ['class' => yii\caching\ArrayCache::class],
        'perfbase' => [
            'class' => Perfbase\Yii2\Tests\Fixtures\BufferComponent::class,
            'enabled' => true,
            'sample_rate' => 1.0,
            'api_key' => $settings['api_key'],
            'testUrl' => $settings['url'],
            'sending' => $settings['sending'],
        ],
    ],
]);
Perfbase\Yii2\Tests\Fixtures\TestPerfbaseClientProvider::$client = null;

// Booting takes long enough for one run to finish before the next has begun.
$gate = getenv('PERFBASE_WORKER_GATE');
if ($gate) {
    touch($gate . '-' . getmypid());
    for ($i = 0; $i < 6000 && !file_exists($gate); $i++) {
        usleep(10000);
        clearstatcache();
    }
}

$before = memory_get_usage();
$code = $app->run();
// What the command needed on top of the booted app.
echo 'peak=' . (memory_get_peak_usage() - $before) . "\n";

foreach (Yii::getLogger()->messages as $message) {
    if ($message[2] === 'perfbase') {
        echo 'log: ' . $message[0] . "\n";
    }
}
exit($code);
