<?php

declare(strict_types=1);

namespace Perfbase\Yii2\console;

use Perfbase\SDK\Exception\PerfbaseException;
use Perfbase\Yii2\Buffer\BufferException;
use Perfbase\Yii2\PerfbaseComponent;
use Perfbase\Yii2\Profiling\AbstractProfiler;
use Perfbase\Yii2\Support\CommandLine;
use Perfbase\Yii2\Support\TraceText;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\console\Request;
use yii\console\Response;

/**
 * Sends, clears and shows traces. Never profiled itself.
 */
class PerfbaseController extends Controller
{
    /** @var PerfbaseComponent */
    public $perfbase;

    /** @var bool Show what is waiting and send nothing (sync). */
    public $dryRun = false;

    /** @var bool Delete without asking (clear). */
    public $force = false;

    /** @var string Run this command, print its trace and send nothing (show). */
    public $run = '';

    /**
     * @param string $actionID
     * @return array<int, string>
     */
    public function options($actionID)
    {
        return array_merge(
            parent::options($actionID),
            $actionID === 'sync' ? ['dryRun'] : [],
            $actionID === 'clear' ? ['force'] : [],
            $actionID === 'show' ? ['run'] : []
        );
    }

    /**
     * Sends the buffered traces to Perfbase.
     */
    public function actionSync(): int
    {
        try {
            $buffer = $this->perfbase->getBuffer();

            if ($buffer === null) {
                $this->stdout("Traces are sent at once (sending mode \"sync\"), nothing is buffered.\n");
                return ExitCode::OK;
            }

            if ($this->dryRun) {
                $this->stdout(sprintf(
                    "%d traces waiting (%d bytes) in %s.\n",
                    $buffer->count(),
                    $buffer->bytes(),
                    $buffer->location()
                ));
                return ExitCode::OK;
            }

            $result = $this->perfbase->createSender($buffer)->send();
        } catch (BufferException | PerfbaseException $e) {
            return $this->failed($e->getMessage());
        } catch (\Throwable $e) {
            // The class only: a database error can quote a trace.
            return $this->failed(sprintf('sending failed (%s), the traces are kept.', get_class($e)));
        }

        $this->stdout(sprintf("Sent %d traces.\n", $result['sent']));

        // Already logged by the sender.
        if ($result['error'] !== null) {
            $this->stderr('Perfbase: ' . $result['error'] . "\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        return ExitCode::OK;
    }

    /**
     * Deletes the buffered traces without sending them.
     */
    public function actionClear(): int
    {
        try {
            $buffer = $this->perfbase->getBuffer();

            if ($buffer === null) {
                $this->stdout("Traces are sent at once (sending mode \"sync\"), nothing is buffered.\n");
                return ExitCode::OK;
            }

            $waiting = $buffer->count();

            // confirm() says yes by itself when not interactive, so --force is asked for there.
            if (
                $waiting === 0
                || (!$this->force && (!$this->interactive || !$this->confirm("Delete $waiting waiting traces unsent?")))
            ) {
                $this->stdout("Nothing was deleted.\n");
                return ExitCode::OK;
            }

            $this->stdout(sprintf("Deleted %d traces.\n", $buffer->clear()));
            $buffer->renewCachedBytes();
        } catch (BufferException $e) {
            return $this->failed($e->getMessage());
        } catch (\Throwable $e) {
            return $this->failed(sprintf('clearing failed (%s).', get_class($e)));
        }

        return ExitCode::OK;
    }

    /**
     * Prints what a trace holds, without sending it.
     */
    public function actionShow(): int
    {
        if (!function_exists('perfbase_decode')) {
            return $this->refused('The installed Perfbase extension cannot print traces. Update it, then try again.');
        }

        $status = ExitCode::OK;
        $failure = null;

        if ($this->run !== '') {
            $traces = AbstractProfiler::capture(function () use (&$status, &$failure): void {
                try {
                    $status = $this->runCommand($this->run);
                } catch (\Throwable $e) {
                    // Its trace is printed first.
                    $failure = $e;
                }
            });
            if ($traces === [] && $failure === null) {
                return $this->refused(
                    'Nothing was recorded. See "enabled", "include" and "exclude" of the perfbase component.'
                );
            }
        } else {
            try {
                $buffer = $this->perfbase->getBuffer();
                if ($buffer === null) {
                    return $this->refused(
                        'Traces are sent at once, so none is waiting. Name a command: yii perfbase/show --run="..."'
                    );
                }
                $newest = $buffer->newest();
            } catch (BufferException $e) {
                return $this->failed($e->getMessage());
            } catch (\Throwable $e) {
                return $this->failed(sprintf('reading failed (%s).', get_class($e)));
            }
            if ($newest === null) {
                $this->stdout("No trace is waiting.\n");
                return ExitCode::OK;
            }
            $traces = [$newest];
        }

        foreach ($traces as $payload) {
            $trace = perfbase_decode($payload);
            if ($trace === false) {
                return $this->refused('The trace is damaged.');
            }
            foreach (TraceText::lines($trace) as $line) {
                $this->stdout($line . "\n");
            }
        }

        if ($failure !== null) {
            throw $failure;
        }

        return $status;
    }

    /** As `yii` itself would run the line, in this process. */
    private function runCommand(string $line): int
    {
        [$route, $params] = (new Request(['params' => CommandLine::split($line)]))->resolve();
        if (!$this->interactive) {
            $params += ['interactive' => false];
        }

        /** @var \yii\console\Application $app */
        $app = \Yii::$app;

        return $this->perfbase->asOwnRun(static function () use ($app, $route, $params): int {
            $result = $app->runAction($route, $params);

            return $result instanceof Response ? $result->exitStatus : (int) $result;
        });
    }

    private function refused(string $message): int
    {
        $this->stderr($message . "\n");

        return ExitCode::UNSPECIFIED_ERROR;
    }

    private function failed(string $message): int
    {
        \Yii::warning('Perfbase: ' . $message, 'perfbase');
        $this->stderr('Perfbase: ' . $message . "\n");

        return ExitCode::UNSPECIFIED_ERROR;
    }
}
