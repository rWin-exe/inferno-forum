<?php

declare(strict_types=1);

namespace Inferno\Kernel;

use Closure;
use Inferno\Kernel\Attribute\FromConfig;
use Inferno\Kernel\Exception\ContainerException;
use ReflectionClass;
use ReflectionFunctionAbstract;
use ReflectionMethod;

/**
 * Dependency injection container with constructor autowiring.
 *
 * - Services are shared (one instance per container) unless bound with
 *   {@see Container::factory()}.
 * - What a class asks for is a lazy ghost at first (PHP 8.4): the object is
 *   there, but its constructor runs, and with it whatever it asks for itself,
 *   when it is first used. A controller can so ask for all that its pages
 *   need, and each page builds its part of it.
 * - Constructor parameters marked #[FromConfig('key')] receive config values.
 * - Reflection results are memoised per class so repeated construction is cheap.
 */
final class Container
{
    /** @var array<string, Closure(self): object> */
    private array $factories = [];

    /** @var array<string, bool> id => shared */
    private array $sharedFlags = [];

    /** @var array<string, object> */
    private array $instances = [];

    /** @var array<string, string> abstract => concrete */
    private array $aliases = [];

    /** @var array<string, true> */
    private array $resolving = [];

    /** @var array<string, list<ParameterSpec>> */
    private array $signatures = [];

    public function __construct(private readonly ?Config $config = null)
    {
        $this->instances[self::class] = $this;
        if ($config !== null) {
            $this->instances[Config::class] = $config;
        }
    }

    /**
     * Registers a shared service factory.
     *
     * @param Closure(self): object $factory
     */
    public function singleton(string $id, Closure $factory): void
    {
        unset($this->instances[$id]);
        $this->factories[$id] = $factory;
        $this->sharedFlags[$id] = true;
    }

    /**
     * Registers a factory producing a new instance on every resolution.
     *
     * @param Closure(self): object $factory
     */
    public function factory(string $id, Closure $factory): void
    {
        unset($this->instances[$id]);
        $this->factories[$id] = $factory;
        $this->sharedFlags[$id] = false;
    }

    public function instance(string $id, object $instance): void
    {
        $this->instances[$id] = $instance;
    }

    /**
     * Binds an interface (or abstract class) to a concrete implementation.
     *
     * @param class-string $abstract
     * @param class-string $concrete
     */
    public function bind(string $abstract, string $concrete): void
    {
        $this->aliases[$abstract] = $concrete;
    }

    /** Whether the service has been built already (without building it). */
    public function resolved(string $id): bool
    {
        return isset($this->instances[$id]);
    }

    public function has(string $id): bool
    {
        return isset($this->instances[$id])
            || isset($this->factories[$id])
            || isset($this->aliases[$id])
            || class_exists($id);
    }

    /**
     * @template T of object
     * @param class-string<T>|string $id
     * @return ($id is class-string<T> ? T : object)
     */
    public function get(string $id): object
    {
        if (isset($this->instances[$id])) {
            return $this->instances[$id];
        }

        if (isset($this->aliases[$id])) {
            $object = $this->get($this->aliases[$id]);
            $this->instances[$id] = $object;
            return $object;
        }

        if (isset($this->factories[$id])) {
            $object = $this->guard($id, fn (): object => ($this->factories[$id])($this));
            if ($this->sharedFlags[$id]) {
                $this->instances[$id] = $object;
            }
            return $object;
        }

        $object = $this->build($id);
        $this->instances[$id] = $object;
        return $object;
    }

    /**
     * Invokes a method, resolving its parameters from the given named values,
     * values keyed by class name, and finally the container itself.
     *
     * @param array<string, mixed> $parameters
     */
    public function call(object $instance, string $method, array $parameters = []): mixed
    {
        $reflection = new ReflectionMethod($instance, $method);
        $arguments = $this->resolveArguments($reflection, $parameters, $instance::class . '::' . $method);

        return $reflection->invokeArgs($instance, $arguments);
    }

    /**
     * @template T of object
     * @param class-string<T>|string $class
     * @param array<string, mixed> $arguments
     * @return ($class is class-string<T> ? T : object)
     */
    private function build(string $class, array $arguments = []): object
    {
        if (!class_exists($class)) {
            throw new ContainerException(interface_exists($class)
                ? "Interface {$class} has no binding."
                : "Service {$class} is not defined and is not an existing class.");
        }

        $reflection = new ReflectionClass($class);
        if (!$reflection->isInstantiable()) {
            throw new ContainerException("Class {$class} is not instantiable.");
        }
        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return new $class();
        }

        if ($arguments === [] && $this->resolving !== [] && $reflection->isUserDefined()) {
            return $reflection->newLazyGhost(function (object $ghost) use ($class, $constructor): void {
                $constructor->invokeArgs($ghost, $this->guard($class, fn (): array => $this->constructorArguments($class, [])));
            });
        }

        return $this->guard($class, fn (): object => new $class(...$this->constructorArguments($class, $arguments)));
    }

    /**
     * @param class-string $class
     * @param array<string, mixed> $overrides
     * @return list<mixed>
     */
    private function constructorArguments(string $class, array $overrides): array
    {
        $specs = $this->signatures[$class] ??= $this->describeConstructor($class);
        $arguments = [];
        foreach ($specs as $spec) {
            $arguments[] = $this->resolveSpec($spec, $overrides, $class);
        }
        return $arguments;
    }

    /**
     * @param class-string $class
     * @return list<ParameterSpec>
     */
    private function describeConstructor(string $class): array
    {
        $constructor = new ReflectionClass($class)->getConstructor();
        return $constructor === null ? [] : array_map(ParameterSpec::fromReflection(...), $constructor->getParameters());
    }

    /**
     * @param array<string, mixed> $parameters
     * @return list<mixed>
     */
    private function resolveArguments(ReflectionFunctionAbstract $function, array $parameters, string $context): array
    {
        $arguments = [];
        foreach ($function->getParameters() as $parameter) {
            $arguments[] = $this->resolveSpec(ParameterSpec::fromReflection($parameter), $parameters, $context);
        }
        return $arguments;
    }

    /**
     * @param array<string, mixed> $provided
     */
    private function resolveSpec(ParameterSpec $spec, array $provided, string $context): mixed
    {
        if (array_key_exists($spec->name, $provided)) {
            return $provided[$spec->name];
        }

        if ($spec->configKey !== null) {
            if ($this->config === null) {
                throw new ContainerException("Cannot inject config '{$spec->configKey}' into {$context}: no config loaded.");
            }
            $value = $this->config->get($spec->configKey, $spec->hasDefault ? $spec->default : null);
            if ($value === null && !$spec->nullable && !$spec->hasDefault) {
                throw new ContainerException("Missing config value '{$spec->configKey}' required by {$context}.");
            }
            return $value;
        }

        if ($spec->type !== null && !$spec->builtin) {
            if (array_key_exists($spec->type, $provided)) {
                return $provided[$spec->type];
            }
            if (isset($this->instances[$spec->type])) {
                return $this->instances[$spec->type];
            }
            if ($this->has($spec->type)) {
                return $this->get($spec->type);
            }
        }

        if ($spec->hasDefault) {
            return $spec->default;
        }
        if ($spec->nullable) {
            return null;
        }

        throw new ContainerException(sprintf(
            'Unable to resolve parameter $%s%s of %s.',
            $spec->name,
            $spec->type !== null ? " ({$spec->type})" : '',
            $context,
        ));
    }

    /**
     * Detects circular dependencies while resolving $id.
     *
     * @template R
     * @param Closure(): R $resolve
     * @return R
     */
    private function guard(string $id, Closure $resolve): mixed
    {
        if (isset($this->resolving[$id])) {
            $chain = implode(' -> ', [...array_keys($this->resolving), $id]);
            throw new ContainerException("Circular dependency detected: {$chain}");
        }

        $this->resolving[$id] = true;
        try {
            return $resolve();
        } finally {
            unset($this->resolving[$id]);
        }
    }
}
