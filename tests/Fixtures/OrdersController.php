<?php

declare(strict_types=1);

namespace Perfbase\Yii2\Tests\Fixtures;

use yii\console\Controller;

/**
 * Commands of an application, for `perfbase/show --run`.
 */
class OrdersController extends Controller
{
    public static ?CollectingExtension $extension = null;

    /** @var string */
    public $limit = '';

    /**
     * @param string $actionID
     * @return array<int, string>
     */
    public function options($actionID)
    {
        return array_merge(parent::options($actionID), ['limit']);
    }

    public function actionImport(): int
    {
        $this->record('import of ' . $this->limit);
        echo "imported\n";

        return 3;
    }

    public function actionAll(): int
    {
        $this->run('/orders/import', ['limit' => '2']);

        return 0;
    }

    public function actionFail(): int
    {
        $this->record('failing');
        throw new \RuntimeException('made-up failure');
    }

    private function record(string $call): void
    {
        if (self::$extension !== null) {
            self::$extension->call($call);
        }
    }
}
