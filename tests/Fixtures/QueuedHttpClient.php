<?php

declare(strict_types=1);

namespace Perfbase\Yii2\Tests\Fixtures;

use Perfbase\SDK\Http\HttpClientInterface;
use Perfbase\SDK\SubmitResult;

/**
 * Answers each request with the next queued status code or throwable.
 */
class QueuedHttpClient implements HttpClientInterface
{
    /** @var array<int, int|\Throwable> */
    private array $answers;

    /** @var array<int, string> */
    public array $bodies = [];

    /**
     * @param array<int, int|\Throwable> $answers
     */
    public function __construct(array $answers = [])
    {
        $this->answers = $answers;
    }

    public function post(string $uri, array $options = []): SubmitResult
    {
        $this->bodies[] = (string) ($options['body'] ?? '');

        $answer = array_shift($this->answers) ?? 202;
        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return $answer < 300
            ? SubmitResult::success($answer)
            : SubmitResult::retryableFailure($answer, 'refused');
    }
}
