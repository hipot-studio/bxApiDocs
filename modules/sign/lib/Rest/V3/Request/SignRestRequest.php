<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Request;

use Bitrix\Main\Context;
use Bitrix\Main\Error;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\SystemException;
use Bitrix\Rest\V3\Exception\InvalidJsonException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\Structure;
use Bitrix\Sign\Rest\V3\Attribute\FreeMap;

/**
 * Base request of the sign REST v3 methods: checks the raw JSON before the core assigns it.
 *
 * The core casts values on assignment (true, 1.9 and "1e3" become integers) and drops unknown keys
 * silently. Here an unknown key or a value of a wrong JSON type refuses the call instead. Types other
 * than int and string are left to the core; the range of a value is a rule of the property.
 */
abstract class SignRestRequest extends Request
{
	private const TRANSPORT_KEYS = ['auth', 'access_token', 'auth_connector', 'state'];
	private const TYPE_INT = 'int';
	private const TYPE_STRING = 'string';
	private const INTEGER_STRING_PATTERN = '/\A(0|[1-9]\d{0,9})\z/';

	public static function create(HttpRequest $httpRequest, string $dtoClass, array $options = []): static
	{
		$contract = self::describeContract();
		self::checkInput(self::readInput($httpRequest), $contract);

		return parent::create($httpRequest, $dtoClass, $options);
	}

	/**
	 * Keys of the nested structures and the JSON types of their values, by property name.
	 * An array or core structure property needs a shape here unless it is marked #[FreeMap].
	 *
	 * @return array<string, array<string, 'int'|'string'>>
	 */
	protected static function getNestedShapes(): array
	{
		return [];
	}

	/**
	 * @return array<string, string|array<string, string>|null> the type of a scalar property,
	 *     the shape of a nested one or null for a value left unchecked, such as a free map
	 */
	private static function describeContract(): array
	{
		$shapes = static::getNestedShapes();
		$contract = [];

		foreach ((new \ReflectionClass(static::class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property)
		{
			$name = $property->getName();
			$type = $property->getType();
			$typeName = $type instanceof \ReflectionNamedType ? $type->getName() : null;
			$hasShape = array_key_exists($name, $shapes);
			$isFreeMap = $property->getAttributes(FreeMap::class) !== [];

			if ($typeName !== 'array' && !self::isStructure($type))
			{
				if ($hasShape || $isFreeMap)
				{
					throw self::configurationError($name, 'a nested shape or #[FreeMap] on a property that is not an array');
				}

				$contract[$name] = $typeName;

				continue;
			}

			if ($hasShape && $isFreeMap)
			{
				throw self::configurationError($name, 'both a nested shape and #[FreeMap]');
			}
			if (!$hasShape && !$isFreeMap)
			{
				throw self::configurationError($name, 'an array without a nested shape or #[FreeMap]');
			}

			$contract[$name] = $hasShape ? self::checkShape($name, $shapes[$name]) : null;
			unset($shapes[$name]);
		}

		if ($shapes !== [])
		{
			throw self::configurationError((string)array_key_first($shapes), 'a nested shape of an unknown property');
		}

		return $contract;
	}

	private static function isStructure(?\ReflectionType $type): bool
	{
		return $type instanceof \ReflectionNamedType
			&& !$type->isBuiltin()
			&& is_subclass_of($type->getName(), Structure::class);
	}

	private static function checkShape(string $name, array $shape): array
	{
		foreach ($shape as $type)
		{
			if ($type !== self::TYPE_INT && $type !== self::TYPE_STRING)
			{
				throw self::configurationError($name, 'a nested shape with a type other than int or string');
			}
		}

		return $shape;
	}

	private static function configurationError(string $property, string $problem): \LogicException
	{
		return new \LogicException(
			sprintf('Request configuration error: %s::$%s has %s', static::class, $property, $problem),
		);
	}

	/**
	 * php://input belongs to the request of the hit. A request built in-process, such as the one of a
	 * command of a batch, carries its own JSON, even an empty one, while php://input holds the whole batch.
	 */
	private static function readInput(HttpRequest $httpRequest): array
	{
		$isRequestOfHit = $httpRequest === Context::getCurrent()?->getRequest();

		try
		{
			if ($isRequestOfHit && empty($httpRequest->getJsonList()->getValues()) && !empty($httpRequest::getInput()))
			{
				$httpRequest->decodeJsonStrict();
			}

			return $httpRequest->getJsonList()->getValues();
		}
		catch (SystemException)
		{
			throw new InvalidJsonException();
		}
	}

	private static function checkInput(array $input, array $contract): void
	{
		foreach ($input as $key => $value)
		{
			$key = (string)$key;
			if (in_array($key, self::TRANSPORT_KEYS, true))
			{
				continue;
			}
			if (!array_key_exists($key, $contract))
			{
				self::refuse('Unknown parameter', $key);
			}

			// the core treats null as an absent value
			if ($value === null || $contract[$key] === null)
			{
				continue;
			}

			if (is_array($contract[$key]))
			{
				self::checkNestedInput($value, $contract[$key], $key);
			}
			elseif (!self::isOfType($value, $contract[$key]))
			{
				self::refuse(self::describeExpectedType($contract[$key]), $key);
			}
		}
	}

	private static function checkNestedInput(mixed $value, array $shape, string $path): void
	{
		if (!is_array($value))
		{
			self::refuse('An object is expected', $path);
		}

		foreach ($value as $key => $item)
		{
			$key = (string)$key;
			$itemPath = $path . '.' . $key;
			if (!array_key_exists($key, $shape))
			{
				self::refuse('Unknown parameter', $itemPath);
			}

			if (!self::isOfType($item, $shape[$key]))
			{
				self::refuse(self::describeExpectedType($shape[$key]), $itemPath);
			}
		}
	}

	private static function isOfType(mixed $value, string $type): bool
	{
		return match ($type)
		{
			self::TYPE_INT => is_int($value) || (is_string($value) && preg_match(self::INTEGER_STRING_PATTERN, $value) === 1),
			self::TYPE_STRING => is_string($value),
			default => true,
		};
	}

	private static function describeExpectedType(string $type): string
	{
		return $type === self::TYPE_INT ? 'An integer is expected' : 'A string is expected';
	}

	private static function refuse(string $message, string $field): never
	{
		throw new RequestValidationException([new Error($message, $field)]);
	}
}
