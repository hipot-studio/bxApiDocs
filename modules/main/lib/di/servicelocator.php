<?php

namespace Bitrix\Main\DI;

use Bitrix\Main\Config\Configuration;
use Bitrix\Main\DI\Exception\RegistrationException;
use Bitrix\Main\DI\Exception\ServiceNotFoundException;
use Bitrix\Main\DI\Exception\CircularDependencyException;
use Bitrix\Main\ObjectNotFoundException;
use Closure;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionException;
use ReflectionNamedType;

final class ServiceLocator implements ContainerInterface
{
	/** @var string[][] */
	private array $services = [];
	private array $instantiated = [];
	private array $nonSingletonServices = [];

	private static ServiceLocator $instance;

	private array $callStack = [];

	private function __construct()
	{}

	private function __clone()
	{}

	public static function getInstance(): self
	{
		if (!isset(self::$instance))
		{
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Adds service to locator.
	 *
	 * @param string $code
	 * @param mixed $service
	 */
	public function addInstance(string $code, mixed $service): void
	{
		$this->instantiated[$code] = $service;
	}

	/**
	 * Adds service with lazy initialization.
	 *
	 * @param string $id
	 * @param array $configuration
	 *
	 * @return void
	 *
	 * @throws RegistrationException
	 */
	public function addInstanceLazy(string $id, $configuration): void
	{
		if (!isset($configuration['className']) && !isset($configuration['constructor']))
		{
			throw new RegistrationException(
				"Could not register service {{$id}}." .
				"There is no {className} to find class or {constructor} to build instance."
			);
		}

		$furtherClassMetadata = $configuration['className'] ?? $configuration['constructor'];

		$this->services[$id] = [$furtherClassMetadata, $configuration['constructorParams'] ?? []];

		if (isset($configuration['singleton']) && $configuration['singleton'] === false)
		{
			$this->nonSingletonServices[$id] = true;
		}
	}

	/**
	 * Registers services by module settings, which is stored in {moduleName}/.settings.php.
	 *
	 * @param string $moduleName
	 *
	 * @throws RegistrationException
	 */
	public function registerByModuleSettings(string $moduleName): void
	{
		$configuration = Configuration::getInstance($moduleName);
		$services = $configuration['services'] ?? [];
		foreach ($services as $code => $config)
		{
			if ($this->has($code))
			{
				//It means that there is overridden service in global .setting.php or extra settings.
				//Or probably service was registered manually.
				continue;
			}

			$this->addInstanceLazy($code, $config);
		}
	}

	/**
	 * Registers services by project settings, which is stored .settings.php.
	 *
	 * @throws RegistrationException
	 */
	public function registerByGlobalSettings(): void
	{
		$configuration = Configuration::getInstance();
		$services = $configuration['services'] ?? [];
		foreach ($services as $code => $config)
		{
			$this->addInstanceLazy($code, $config);
		}
	}

	/**
	 * Checks whether the service with code exists.
	 *
	 * @param string $id
	 *
	 * @return bool
	 */
	public function has(string $id): bool
	{
		return isset($this->services[$id]) || isset($this->instantiated[$id]);
	}

	/**
	 * Returns services by code.
	 *
	 * @template T
	 *
	 * @param string|class-string<T> $id
	 *
	 * @return T|object|null
	 * @throws ObjectNotFoundException|ServiceNotFoundException|CircularDependencyException
	 */
	public function get(string $id): mixed
	{
		if (isset($this->instantiated[$id]))
		{
			return $this->instantiated[$id];
		}

		$object = $this->make($id);

		if (!isset($this->nonSingletonServices[$id]))
		{
			$this->instantiated[$id] = $object;
		}

		return $object;
	}

	/**
	 * Creates an object without reading or updating its cached service instance.
	 * Dependencies are resolved through get() and keep their configured lifetime.
	 *
	 * @template T
	 * @param string|class-string<T> $className
	 * @return T|object
	 * @throws ServiceNotFoundException|CircularDependencyException|ObjectNotFoundException
	 */
	public function make(string $className): object
	{
		$this->checkCircularDependency($className);
		try
		{
			if ($this->isInterfaceKey($className) || $this->isAbstractClassKey($className))
			{
				return $this->resolveInterfaceOrAbstractClass($className);
			}
			if ($this->isClassKey($className))
			{
				return $this->resolveClass($className);
			}

			return $this->createItemByServiceName($className);
		}
		finally
		{
			$this->popCallStack();
		}
	}

	/**
	 * @template T
	 *
	 * @param string|class-string<T> $id
	 *
	 * @return T|object
	 *
	 * @throws ServiceNotFoundException|CircularDependencyException|ObjectNotFoundException
	 */
	private function resolveInterfaceOrAbstractClass(string $id): object
	{
		[$classOrClosure, $args] = $this->services[$id];
		if ($classOrClosure instanceof Closure)
		{
			return $classOrClosure(...(is_array($args) ? $args : []));
		}

		return $this->createItemByClassName($classOrClosure);
	}

	/**
	 * @template T
	 *
	 * @param string|class-string<T> $id
	 *
	 * @return T|object
	 *
	 * @throws ServiceNotFoundException|CircularDependencyException|ObjectNotFoundException
	 */
	private function resolveClass(string $id): object
	{
		if (!class_exists($id))
		{
			throw new ServiceNotFoundException("Could not find service by code {$id}.");
		}

		return $this->createItemByClassName($id);
	}

	/**
	 * @template T
	 *
	 * @param string|class-string<T> $className
	 *
	 * @return T|object
	 *
	 * @throws ServiceNotFoundException|CircularDependencyException|ObjectNotFoundException
	 */
	private function createItemByClassName(string $className): object
	{
		try
		{
			return $this->createObjectWithFullConstruct($className);
		}
		catch (ReflectionException $exception)
		{
			throw new ServiceNotFoundException(
				$exception->getMessage()
			);
		}
	}

	/**
	 * Returns object from service config
	 */
	private function createItemByServiceName(string $serviceName): object
	{
		[$class, $args] = $this->services[$serviceName];

		if ($class instanceof Closure)
		{
			return $class();
		}

		if ($args instanceof Closure)
		{
			$args = $args();
		}

		return new $class(...array_values($args));
	}

	/**
	 * @throws CircularDependencyException
	 */
	private function checkCircularDependency(string $className): void
	{
		if ($this->isCallStacked($className))
		{
			$path = implode(' -> ', $this->callStack) . " -> $className";

			throw new CircularDependencyException(
				'Cyclic dependency detected for service: ' . $path
			);
		}

		$this->addCallStack($className);
	}

	/**
	 * @throws ServiceNotFoundException
	 */
	private function getConstructorParams(ReflectionClass $class): array
	{
		$constructor = $class->getConstructor();
		if ($constructor !== null && !$constructor->isPublic())
		{
			throw new ServiceNotFoundException(
				$class->getName() . ' constructor must be is public'
			);
		}

		return $constructor?->getParameters() ?? [];
	}

	/**
	 * @throws CircularDependencyException|ObjectNotFoundException|ServiceNotFoundException
	 */
	private function resolveConstructorDependencies(array $params, string $className): array
	{
		if (empty($params))
		{
			return [];
		}

		$paramsForClass = [];
		foreach ($params as $param)
		{
			$type = $param->getType();
			if (!$type instanceof ReflectionNamedType)
			{
				throw new ServiceNotFoundException(
					$className . ' All parameters in the constructor must have real class type'
				);
			}

			$classNameInParams = $type->getName();
			if ($param->isDefaultValueAvailable())
			{
				$paramsForClass[] = $param->getDefaultValue();
				continue;
			}

			if (!class_exists($classNameInParams) && !interface_exists($classNameInParams))
			{
				throw new ServiceNotFoundException(
					"For {$className} error in params: {$classNameInParams} must be an existing class, interface or abstract class"
				);
			}

			$paramsForClass[] = $this->get($classNameInParams);
		}

		return $paramsForClass;
	}

	/**
	 * @template T
	 *
	 * @param  ReflectionClass        $class
	 * @param  array                  $paramsForClass
	 * @param  string|class-string<T> $className
	 *
	 * @return T|object
	 */
	private function createInstance(ReflectionClass $class, array $paramsForClass, string $className): object
	{
		$object = $class->newInstanceArgs($paramsForClass);
		if (empty($object))
		{
			throw new ServiceNotFoundException(
				'Failed to create component ' . $className
			);
		}

		return $object;
	}

	/**
	 * @template T
	 * @param string|class-string<T> $className
	 *
	 * @return T|object
	 *
	 * @throws CircularDependencyException|ObjectNotFoundException|ReflectionException|ServiceNotFoundException
	 */
	private function createObjectWithFullConstruct(string $className): object
	{
		$class = new ReflectionClass($className);
		$params = $this->getConstructorParams($class);
		if (empty($params))
		{
			return new $className();
		}

		$paramsForClass = $this->resolveConstructorDependencies($params, $className);

		return $this->createInstance($class, $paramsForClass, $className);
	}

	private function addCallStack(string $className): void
	{
		$this->callStack[] = $className;
	}

	private function popCallStack(): void
	{
		array_pop($this->callStack);
	}

	private function isCallStacked(string $className): bool
	{
		return in_array($className, $this->callStack, true);
	}

	private function isInterfaceKey(string $id): bool
	{
		return interface_exists($id) && isset($this->services[$id]);
	}

	private function isAbstractClassKey(string $id): bool
	{
		return isset($this->services[$id]) && class_exists($id) && (new ReflectionClass($id))->isAbstract();
	}

	private function isClassKey(string $id): bool
	{
		return !isset($this->services[$id]);
	}
}
