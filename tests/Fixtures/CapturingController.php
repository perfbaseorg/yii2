<?php

declare(strict_types=1);

namespace Perfbase\Yii2\Tests\Fixtures;

use Perfbase\Yii2\console\PerfbaseController;

/**
 * Keeps what a command writes and answers its question.
 */
class CapturingController extends PerfbaseController
{
    public string $output = '';
    public bool $confirmAnswer = false;

    public function stdout($string)
    {
        $this->output .= $string;

        return strlen($string);
    }

    public function stderr($string)
    {
        return $this->stdout($string);
    }

    public function confirm($message, $default = false)
    {
        $this->output .= $message;

        return $this->confirmAnswer;
    }
}
