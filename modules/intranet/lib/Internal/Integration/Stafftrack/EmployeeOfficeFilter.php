<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\StaffTrack;

use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\StaffTrack\Public\Provider\EmployeeOfficeFilterProvider;

final class EmployeeOfficeFilter
{
	public const FIELD_ID = 'STAFFTRACK_OFFICE';
	public const NO_OFFICE = 'none';

	private static array $availabilityCache = [];

	public static function isAvailable(int $viewerId): bool
	{
		if ($viewerId <= 0)
		{
			return false;
		}

		return self::$availabilityCache[$viewerId] ??= self::resolveAvailability($viewerId);
	}

	/**
	 * @return array<int, string>
	 */
	public static function getOfficeTitles(): array
	{
		try
		{
			return self::getProvider()?->getOfficeTitles() ?? [];
		}
		catch (\Throwable $exception)
		{
			self::writeToLog($exception);

			return [];
		}
	}

	public static function applyToOrmFilter(array $filter, int $viewerId): array
	{
		if (!array_key_exists(self::FIELD_ID, $filter))
		{
			return $filter;
		}

		$values = self::normalizeValues($filter[self::FIELD_ID]);
		unset($filter[self::FIELD_ID]);

		if ($values === [])
		{
			return $filter;
		}

		$filter[] = self::isAvailable($viewerId)
			? self::buildCondition($values) ?? ['=ID' => 0]
			: ['=ID' => 0]
		;

		return $filter;
	}

	/**
	 * @param list<string|int> $values
	 */
	private static function buildCondition(array $values): ?array
	{
		$isNoOfficeChosen = in_array(self::NO_OFFICE, $values, true);
		$officeIds = array_values(array_filter($values, 'is_int'));

		if (!$isNoOfficeChosen && $officeIds === [])
		{
			return null;
		}

		try
		{
			$provider = self::getProvider();
			if ($provider === null)
			{
				return null;
			}

			$conditions = [];
			if ($isNoOfficeChosen)
			{
				$conditions[] = ['!@ID' => new SqlExpression($provider->getAnyOfficeUserIdsSql())];
			}

			$assignedSql = $provider->getAssignedUserIdsSql($officeIds);
			if ($assignedSql !== null)
			{
				$conditions[] = ['@ID' => new SqlExpression($assignedSql)];
			}
		}
		catch (\Throwable $exception)
		{
			self::writeToLog($exception);

			return null;
		}

		if ($conditions === [])
		{
			return null;
		}

		return count($conditions) === 1
			? $conditions[0]
			: ['LOGIC' => 'OR', ...$conditions]
		;
	}

	/**
	 * @return list<string|int>
	 */
	private static function normalizeValues(mixed $values): array
	{
		$result = [];
		foreach (is_array($values) ? $values : [$values] as $value)
		{
			if (!is_scalar($value))
			{
				continue;
			}

			$value = (string)$value;
			if ($value === self::NO_OFFICE)
			{
				$result[] = self::NO_OFFICE;
			}
			elseif (is_numeric($value) && (int)$value > 0)
			{
				$result[] = (int)$value;
			}
		}

		return $result;
	}

	private static function resolveAvailability(int $viewerId): bool
	{
		try
		{
			return self::getProvider()?->isAvailableTo($viewerId) ?? false;
		}
		catch (\Throwable $exception)
		{
			self::writeToLog($exception);

			return false;
		}
	}

	private static function writeToLog(\Throwable $exception): void
	{
		Application::getInstance()->getExceptionHandler()->writeToLog($exception);
	}

	private static function getProvider(): ?EmployeeOfficeFilterProvider
	{
		if (
			!Loader::includeModule('stafftrack')
			|| !class_exists(EmployeeOfficeFilterProvider::class)
		)
		{
			return null;
		}

		return ServiceLocator::getInstance()->get(EmployeeOfficeFilterProvider::class);
	}
}
