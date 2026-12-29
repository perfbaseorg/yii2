<?php

declare(strict_types=1);

namespace Perfbase\Yii2;

use Perfbase\Yii2\Lifecycle\ConsoleCommandLifecycle;
use Perfbase\Yii2\Lifecycle\HttpRequestLifecycle;
use Perfbase\Yii2\Profiling\AbstractProfiler;
use Perfbase\Yii2\console\PerfbaseController;
use yii\base\ActionEvent;
use yii\base\Application as BaseApplication;
use yii\base\Event;
use yii\base\ErrorHandler;
use yii\base\ExitException;
use yii\console\Application as ConsoleApplication;
use yii\console\controllers\MigrateController;
use yii\web\Application as WebApplication;

class PerfbaseBootstrap
{
    private PerfbaseComponent $component;
    private ?AbstractProfiler $activeLifecycle = null;
    private bool $bootstrapped = false;

    public function __construct(PerfbaseComponent $component)
    {
        $this->component = $component;
    }

    public function bootstrap(BaseApplication $app): void
    {
        if ($this->bootstrapped) {
            return;
        }

        $this->bootstrapped = true;

        if ($app instanceof ConsoleApplication) {
            $this->registerCommands($app);
        }

        $app->on(BaseApplication::EVENT_BEFORE_ACTION, function (ActionEvent $event) use ($app): void {
            $this->handleBeforeAction($app, $event);
        });

        $app->on(BaseApplication::EVENT_AFTER_REQUEST, function () use ($app): void {
            $this->finalizeLifecycle($app);
        });

        if ($app->has('errorHandler')) {
            $errorHandler = $app->get('errorHandler');
            if ($errorHandler instanceof ErrorHandler && defined(ErrorHandler::class . '::EVENT_SHUTDOWN')) {
                $errorHandler->on(ErrorHandler::EVENT_SHUTDOWN, function () use ($app): void {
                    $this->finalizeLifecycle($app);
                });
            }
        }
    }

    /**
     * Run a console command as a run of its own, for `perfbase/show`.
     *
     * @param callable(): int $run Returns the command's status
     */
    public function asOwnRun(callable $run): int
    {
        $outer = $this->activeLifecycle;
        // handleBeforeAction() starts a new one for the command.
        $this->activeLifecycle = null;
        $status = 1;

        try {
            $status = $run();
        } catch (ExitException $e) {
            $status = (int) $e->statusCode;
        } catch (\Throwable $e) {
            $this->withActive(static function (AbstractProfiler $lifecycle) use ($e): void {
                $lifecycle->setException($e);
            });
            throw $e;
        } finally {
            $this->withActive(static function (AbstractProfiler $lifecycle) use ($status): void {
                $lifecycle->setExitCode($status);
                $lifecycle->stopProfiling();
            });
            $this->activeLifecycle = $outer;
        }

        return $status;
    }

    private function withActive(callable $use): void
    {
        if ($this->activeLifecycle !== null) {
            $use($this->activeLifecycle);
        }
    }

    /**
     * `yii perfbase/sync` and `perfbase/clear`, and in database mode the
     * package's migration for `yii migrate`.
     */
    private function registerCommands(ConsoleApplication $app): void
    {
        if (!isset($app->controllerMap['perfbase'])) {
            $app->controllerMap['perfbase'] = ['class' => PerfbaseController::class, 'perfbase' => $this->component];
        }

        // Yii finds namespaced migrations through an alias of the namespace.
        \Yii::setAlias('@Perfbase/Yii2', __DIR__);

        $sending = $this->component->getConfig()['sending'];
        if ($sending['mode'] !== 'database') {
            return;
        }

        $migrate = $app->controllerMap['migrate'] ?? MigrateController::class;
        $migrate = is_array($migrate) ? $migrate : ['class' => $migrate];
        $namespaces = (array) ($migrate['migrationNamespaces'] ?? []);
        $namespaces[] = 'Perfbase\\Yii2\\migrations';
        $migrate['migrationNamespaces'] = array_values(array_unique($namespaces));
        $app->controllerMap['migrate'] = $migrate;
    }

    private function handleBeforeAction(BaseApplication $app, ActionEvent $event): void
    {
        if ($this->activeLifecycle !== null) {
            return;
        }

        try {
            if ($app instanceof WebApplication) {
                $this->activeLifecycle = new HttpRequestLifecycle($app, $event->action, $this->component);
            } elseif ($app instanceof ConsoleApplication) {
                $this->activeLifecycle = new ConsoleCommandLifecycle($app, $event->action, $this->component);
            } else {
                return;
            }

            $this->activeLifecycle->startProfiling();
        } catch (\Throwable $throwable) {
            $this->activeLifecycle = null;
            $this->component->getErrorHandler()->handle($throwable, 'yii2_before_action');
        }
    }

    private function finalizeLifecycle(BaseApplication $app): void
    {
        if ($this->activeLifecycle === null) {
            return;
        }

        try {
            if ($app->has('errorHandler')) {
                $errorHandler = $app->get('errorHandler');
                if ($errorHandler instanceof ErrorHandler && $errorHandler->exception instanceof \Throwable) {
                    $this->activeLifecycle->setException($errorHandler->exception);
                }
            }

            if ($this->activeLifecycle instanceof HttpRequestLifecycle && $app instanceof WebApplication) {
                $this->activeLifecycle->setResponseStatusCode($app->getResponse()->getStatusCode());
            }

            if ($this->activeLifecycle instanceof ConsoleCommandLifecycle && $app instanceof ConsoleApplication) {
                $exitCode = $this->resolveConsoleExitCode($app);
                if ($exitCode !== null) {
                    $this->activeLifecycle->setExitCode($exitCode);
                }
            }
        } catch (\Throwable $throwable) {
            $this->component->getErrorHandler()->handle($throwable, 'yii2_finalize');
        } finally {
            // Stopping also clears the trace, so it must run even if the above threw.
            $lifecycle = $this->activeLifecycle;
            $this->activeLifecycle = null;
            $lifecycle->stopProfiling();
        }
    }

    private function resolveConsoleExitCode(ConsoleApplication $app): ?int
    {
        $response = $app->getResponse();

        foreach (['getExitStatus', 'getExitCode'] as $method) {
            if (method_exists($response, $method)) {
                $value = $response->$method();
                if (is_int($value)) {
                    return $value;
                }
            }
        }

        foreach (['exitStatus', 'exitCode'] as $property) {
            if (isset($response->$property) && is_int($response->$property)) {
                return $response->$property;
            }
        }

        return null;
    }
}
