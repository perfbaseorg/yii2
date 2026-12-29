<?php

declare(strict_types=1);

namespace Perfbase\Yii2\Tests\Fixtures;

use Perfbase\SDK\Extension\ExtensionInterface;

/**
 * Like the real extension, keeps calls and attributes until reset().
 */
class CollectingExtension implements ExtensionInterface
{
    /** @var array<int, string> */
    public array $calls = [];

    /** @var array<string, string> */
    public array $attributes = [];

    public bool $failOnSetAttribute = false;

    /** @var array<string, bool> */
    private array $spans = [];

    public function call(string $function): void
    {
        if ($this->spans !== []) {
            $this->calls[] = $function;
        }
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function startSpan(string $spanName, int $flags, array $attributes = []): void
    {
        $this->spans[$spanName] = true;
        $this->attributes = array_merge($this->attributes, $attributes);
    }

    public function stopSpan(string $spanName): void
    {
        unset($this->spans[$spanName]);
    }

    public function getSpanData(string $spanName = ''): string
    {
        return (string) json_encode(['calls' => $this->calls, 'attributes' => $this->attributes]);
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function getWireVersion(): int
    {
        return 1;
    }

    public function getFlags(): int
    {
        return 0;
    }

    public function setAttribute(string $key, string $value): void
    {
        if ($this->failOnSetAttribute) {
            throw new \RuntimeException('cannot set attribute');
        }

        $this->attributes[$key] = $value;
    }

    public function reset(): void
    {
        $this->spans = [];
        $this->calls = [];
        $this->attributes = [];
    }
}
