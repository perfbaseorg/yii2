<?php

declare(strict_types=1);

namespace Perfbase\Yii2\Tests\Integration;

use Perfbase\SDK\Config;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase;
use Perfbase\Yii2\Tests\Fixtures\CollectingExtension;
use Perfbase\Yii2\Tests\Fixtures\QueuedHttpClient;
use Perfbase\Yii2\Tests\Fixtures\TestPerfbaseClientProvider;
use Perfbase\Yii2\Tests\Fixtures\TestProfiler;
use Perfbase\Yii2\Support\PerfbaseErrorHandler;
use PHPUnit\Framework\TestCase;

class TraceIsolationTest extends TestCase
{
    private CollectingExtension $extension;

    protected function setUp(): void
    {
        parent::setUp();
        $this->extension = new CollectingExtension();
    }

    protected function tearDown(): void
    {
        TestPerfbaseClientProvider::$client = null;
        parent::tearDown();
    }

    public function test_refused_upload_does_not_reach_the_next_trace(): void
    {
        $http = $this->useClient([429, 202]);

        $this->runProfile('first');
        self::assertSame([], $this->extension->calls);
        self::assertSame([], $this->extension->attributes);
        $this->runProfile('second');

        $this->assertOnlyHolds('second', $http->bodies[1]);
    }

    public function test_throwing_upload_does_not_reach_the_next_trace(): void
    {
        $http = $this->useClient([new \RuntimeException('connection lost'), 202]);

        $this->runProfile('first');
        $this->runProfile('second');

        $this->assertOnlyHolds('second', $http->bodies[1]);
    }

    public function test_failing_attribute_still_clears_the_trace(): void
    {
        $this->useClient([]);
        $profiler = $this->profiler();
        $profiler->startProfiling();
        $this->extension->call('first_call');

        $this->extension->failOnSetAttribute = true;
        $profiler->stopProfiling();

        self::assertSame([], $this->extension->calls);
    }

    public function test_span_that_cannot_be_stopped_still_clears_the_trace(): void
    {
        $this->useClient([]);
        $profiler = $this->profiler();
        $profiler->startProfiling();
        $this->extension->call('first_call');

        $client = TestPerfbaseClientProvider::$client;
        self::assertNotNull($client);
        $client->stopTraceSpan('test');
        $profiler->stopProfiling();

        self::assertSame([], $this->extension->calls);
    }

    public function test_inner_profiler_leaves_the_outer_trace_alone(): void
    {
        $http = $this->useClient([]);
        $outer = $this->profiler();
        $outer->startProfiling();
        $this->extension->call('outer_call');

        $inner = $this->profiler();
        $inner->startProfiling();
        $this->extension->call('inner_call');
        $inner->stopProfiling();

        self::assertFalse($inner->hasStarted());

        $outer->stopProfiling();

        self::assertCount(1, $http->bodies);
        self::assertStringContainsString('outer_call', $http->bodies[0]);
        self::assertStringContainsString('inner_call', $http->bodies[0]);
    }

    public function test_exception_message_never_reaches_the_trace(): void
    {
        $http = $this->useClient([]);
        $profiler = $this->profiler();
        $profiler->startProfiling();
        $profiler->setException(new \InvalidArgumentException(
            'No user markerA1@example.test for tok_markerB2 in SELECT markerC3'
        ));
        $profiler->stopProfiling();

        foreach (['markerA1', 'tok_markerB2', 'markerC3'] as $marker) {
            self::assertStringNotContainsString($marker, $http->bodies[0]);
        }
        self::assertSame(
            \InvalidArgumentException::class,
            json_decode($http->bodies[0], true)['attributes']['exception']
        );
    }

    public function test_name_of_an_anonymous_exception_holds_no_path(): void
    {
        $http = $this->useClient([]);
        $profiler = $this->profiler();
        $profiler->startProfiling();
        $profiler->setException(new class ('x') extends \RuntimeException {
        });
        $profiler->stopProfiling();

        $name = json_decode($http->bodies[0], true)['attributes']['exception'];
        self::assertStringEndsWith('@anonymous', $name);
    }

    /**
     * @param array<int, int|\Throwable> $answers
     */
    private function useClient(array $answers): QueuedHttpClient
    {
        $http = new QueuedHttpClient($answers);
        $config = Config::fromArray(['api_key' => 'test-key']);
        TestPerfbaseClientProvider::$client = new Perfbase(
            $config,
            $this->extension,
            new ApiClient($config, $http)
        );

        return $http;
    }

    private function profiler(): TestProfiler
    {
        return new TestProfiler(
            new TestPerfbaseClientProvider(),
            new PerfbaseErrorHandler(false, false),
            ['sample_rate' => 1.0]
        );
    }

    private function runProfile(string $job): void
    {
        $profiler = $this->profiler();
        $profiler->startProfiling();
        $this->extension->call($job . '_call');
        $profiler->setAttribute($job . '_attribute', $job);
        $profiler->stopProfiling();
    }

    private function assertOnlyHolds(string $job, string $body): void
    {
        $trace = json_decode($body, true);

        self::assertSame([$job . '_call'], $trace['calls']);
        self::assertArrayHasKey($job . '_attribute', $trace['attributes']);
        self::assertArrayNotHasKey('first_attribute', $trace['attributes']);
    }
}
