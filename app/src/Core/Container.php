<?php

declare(strict_types=1);

namespace App\Core;

use ReflectionClass;
use ReflectionNamedType;

/**
 * Мінімальний DI-контейнер з autowiring через конструктор.
 * Кожен сервіс — singleton у межах процесу (HTTP-запиту або воркера).
 */
final class Container
{
    /** @var array<string, object> */
    private array $instances = [];

    /** @var array<string, callable(self): object> */
    private array $factories = [];

    public function __construct()
    {
        $this->instances[self::class] = $this;
    }

    /** Явна фабрика для сервісів, яким потрібні скалярні параметри. */
    public function set(string $id, callable $factory): void
    {
        $this->factories[$id] = $factory;
        unset($this->instances[$id]);
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    public function get(string $id): object
    {
        if (isset($this->instances[$id])) {
            return $this->instances[$id];
        }

        $instance = isset($this->factories[$id])
            ? ($this->factories[$id])($this)
            : $this->autowire($id);

        return $this->instances[$id] = $instance;
    }

    private function autowire(string $class): object
    {
        if (!class_exists($class)) {
            throw new \LogicException("Сервіс {$class} не знайдено");
        }

        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return new $class();
        }

        $args = [];
        foreach ($constructor->getParameters() as $param) {
            $type = $param->getType();
            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $args[] = $this->get($type->getName());
            } elseif ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();
            } else {
                throw new \LogicException("Неможливо автоматично створити {$class}: параметр \${$param->getName()}");
            }
        }

        return $reflection->newInstanceArgs($args);
    }
}
