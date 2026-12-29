<?php

declare(strict_types=1);

namespace Perfbase\Yii2\console;

use Perfbase\SDK\Exception\PerfbaseException;
use Perfbase\Yii2\Buffer\BufferException;
use Perfbase\Yii2\PerfbaseComponent;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Sends and clears the buffered traces. Never profiled itself.
 */
class PerfbaseController extends Controller
{
    /** @var PerfbaseComponent */
    public $perfbase;

    /** @var bool Show what is waiting and send nothing (sync). */
    public $dryRun = false;

    /** @var bool Delete without asking (clear). */
    public $force = false;

    /**
     * @param string $actionID
     * @return array<int, string>
     */
    public function options($actionID)
    {
        return array_merge(
            parent::options($actionID),
            $actionID === 'sync' ? ['dryRun'] : [],
            $actionID === 'clear' ? ['force'] : []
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

    private function failed(string $message): int
    {
        \Yii::warning('Perfbase: ' . $message, 'perfbase');
        $this->stderr('Perfbase: ' . $message . "\n");

        return ExitCode::UNSPECIFIED_ERROR;
    }
}
