<?php

namespace Bitrix\BIConnector\Superset\Dashboard\UrlParameter;

use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class ScopeValueValidator
{
	public const ERROR_TYPE = 'invalid_url_parameter_type';
	public const ERROR_FORMAT = 'invalid_url_parameter_format';
	public const ERROR_NOT_ACCESSIBLE = 'invalid_url_parameter';

	/** @var array<string, array<int, bool>> */
	private array $accessAnswers = [];

	public function __construct(private readonly int $userId)
	{
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function checkValue(Parameter $parameter, mixed $rawValue): Result
	{
		$result = new Result();

		if (self::isGlobal($parameter))
		{
			return $result->addError(self::buildNotAccessibleError($parameter, null));
		}

		if (!is_int($rawValue) && !is_string($rawValue))
		{
			return $result->addError(new Error(
				"Url parameter `{$parameter->code()}` must be a single integer id.",
				self::ERROR_TYPE,
				self::buildErrorData($parameter, null),
			));
		}

		$id = is_int($rawValue) ? $rawValue : self::parseId($rawValue);
		if ($id === null)
		{
			return $result->addError(new Error(
				"Url parameter `{$parameter->code()}` value is not a canonical integer id.",
				self::ERROR_FORMAT,
				self::buildErrorData($parameter, null),
			));
		}

		if (!$this->isValueAllowed($parameter, $id))
		{
			return $result->addError(self::buildNotAccessibleError($parameter, $id));
		}

		return $result->setData(['id' => $id]);
	}

	/**
	 * @param Parameter[] $registered
	 */
	public function normalize(array $registered, array $incoming): Result
	{
		$result = new Result();
		$urlParams = [];

		foreach ($registered as $parameter)
		{
			$code = $parameter->code();
			if (self::isGlobal($parameter))
			{
				$urlParams[$code] = (int)ScopeMap::loadGlobalValue($parameter, $this->userId);

				continue;
			}

			$rawValue = $incoming[$code] ?? null;
			if (self::isAbsent($rawValue))
			{
				continue;
			}

			$checked = $this->checkValue($parameter, $rawValue);
			if (!$checked->isSuccess())
			{
				return $result->addError($checked->getErrors()[0]);
			}

			$urlParams[$code] = (string)$checked->getData()['id'];
		}

		return $result->setData(['urlParams' => $urlParams]);
	}

	private function isValueAllowed(Parameter $parameter, int $id): bool
	{
		return $this->accessAnswers[$parameter->code()][$id]
			??= ScopeMap::isParameterValueAllowed($parameter, $this->userId, $id)
		;
	}

	public static function isAbsent(mixed $rawValue): bool
	{
		return $rawValue === null || $rawValue === '';
	}

	private static function isGlobal(Parameter $parameter): bool
	{
		return in_array($parameter, ScopeMap::getGlobals(), true);
	}

	private static function parseId(string $value): ?int
	{
		if (preg_match('/^[0-9]+$/D', $value) !== 1)
		{
			return null;
		}

		$id = filter_var($value, FILTER_VALIDATE_INT);

		return $id === false ? null : $id;
	}

	private static function buildNotAccessibleError(Parameter $parameter, ?int $id): Error
	{
		return new Error(
			"Url parameter `{$parameter->code()}` value is not accessible.",
			self::ERROR_NOT_ACCESSIBLE,
			self::buildErrorData($parameter, $id),
		);
	}

	private static function buildErrorData(Parameter $parameter, ?int $id): array
	{
		return [
			'paramCode' => $parameter->code(),
			'invalidId' => $id,
		];
	}
}
