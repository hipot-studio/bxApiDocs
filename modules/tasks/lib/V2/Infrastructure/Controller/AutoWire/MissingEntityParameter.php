<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Controller\AutoWire;

use Bitrix\Main\Engine\AutoWire\BinderArgumentException;
use Bitrix\Main\Engine\AutoWire\Parameter;
use Bitrix\Main\Result;
use Bitrix\Tasks\V2\Internal\Access\ExistingEntityId;
use Bitrix\Tasks\V2\Internal\Entity\EntityCollectionInterface;
use Bitrix\Tasks\V2\Internal\Entity\EntityInterface;
use Closure;
use ReflectionParameter;

/**
 * The last autowire candidate for entity arguments: it takes over when no exact parameter has captured
 * a value, so the binder never falls back to building a bare entity through the service locator.
 */
final class MissingEntityParameter extends Parameter
{
	private const PRIORITY = 0;

	/**
	 * @param Closure(ReflectionParameter): bool $requiresExistingId
	 */
	public function __construct(private readonly Closure $requiresExistingId)
	{
		parent::__construct(
			EntityInterface::class,
			static fn (string $className): object => new $className(),
		);
	}

	public function getPriority(): int
	{
		return self::PRIORITY;
	}

	public function match(ReflectionParameter $parameter): bool
	{
		$class = $this->buildReflectionClass($parameter);

		return $class !== null
			&& (
				$class->implementsInterface(EntityInterface::class)
				|| $class->implementsInterface(EntityCollectionInterface::class)
			);
	}

	/**
	 * @throws BinderArgumentException
	 */
	public function constructValue(ReflectionParameter $parameter, Result $captureResult, $newThis = null): mixed
	{
		if ($parameter->allowsNull() || $parameter->isDefaultValueAvailable())
		{
			return null;
		}

		$className = $this->buildReflectionClass($parameter)?->getName();
		if ($className === null)
		{
			return null;
		}

		if (!($this->requiresExistingId)($parameter))
		{
			return parent::constructValue($parameter, $captureResult, $newThis);
		}

		throw new BinderArgumentException(
			"Could not construct parameter {{$parameter->getName()}}",
			$parameter,
			[ExistingEntityId::errorForClass($className)],
		);
	}
}
