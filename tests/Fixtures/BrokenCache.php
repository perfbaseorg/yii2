<?php

declare(strict_types=1);

namespace Perfbase\Yii2\Tests\Fixtures;

use yii\caching\ArrayCache;

class BrokenCache extends ArrayCache
{
    protected function getValue($key)
    {
        throw new \RuntimeException('cache down');
    }

    protected function setValue($key, $value, $duration)
    {
        throw new \RuntimeException('cache down');
    }

    protected function addValue($key, $value, $duration)
    {
        throw new \RuntimeException('cache down');
    }
}
