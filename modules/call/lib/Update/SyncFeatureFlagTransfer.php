<?php

declare(strict_types=1);

namespace Bitrix\Call\Update;

use Bitrix\Call\Public\Features\Registry;
use Bitrix\Call\Public\Features\SyncCallFlag;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\AbstractFlag;
use Bitrix\Main\Config\Feature\FeatureFlagTable;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Type\Callback;

/** @internal */
final class SyncFeatureFlagTransfer
{
	private const MODULE_ID = 'call';
	private const FLAG_CLASSES = [
		SyncCallFlag::class,
	];

	public const TRANSFERRED_OPTION = 'sync_feature_flags_transferred';

	public static function runAgent(): ?Callback
	{
		try
		{
			if (Option::get(self::MODULE_ID, self::TRANSFERRED_OPTION, 'N', '') === 'Y')
			{
				return null;
			}

			if (self::isMechanismAvailable() && self::transfer())
			{
				Option::set(self::MODULE_ID, self::TRANSFERRED_OPTION, 'Y');

				return null;
			}
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}

		return new Callback([self::class, 'runAgent']);
	}

	private static function transfer(): bool
	{
		// Either stored value is an explicit decision, independent of defaults and rules.
		$missing = self::getFlagsWithoutRecord(self::FLAG_CLASSES);
		if ($missing === [])
		{
			return true;
		}

		$options = [];
		foreach ($missing as $flagClass)
		{
			$optionName = Registry::getOptionName($flagClass);
			if ($optionName === null)
			{
				return false;
			}

			$options[$optionName] = $flagClass;
		}

		$siteOptions = self::getSiteOptions(array_keys($options));
		$enabled = [];
		foreach ($options as $optionName => $flagClass)
		{
			// Site-specific values must keep using the legacy fallback, not a portal override.
			if (isset($siteOptions[$optionName]))
			{
				continue;
			}

			if (Registry::isLegacyOptionEnabled($optionName))
			{
				$enabled[] = $flagClass;
			}
		}

		if ($enabled === [])
		{
			return true;
		}

		// A stale manager value can skip the write even though the uncached read found no record.
		Feature::clearCache();
		Feature::enable(...$enabled);
		Feature::clearCache();

		// Feature::enable() can log a failed write without throwing.
		return self::getFlagsWithoutRecord($enabled) === [];
	}

	/**
	 * @param string[] $optionNames
	 * @return array<string, true>
	 */
	private static function getSiteOptions(array $optionNames): array
	{
		$connection = Application::getConnection();
		if (!$connection->isTableExists('b_option_site'))
		{
			return [];
		}

		$sqlHelper = $connection->getSqlHelper();
		$moduleId = $sqlHelper->forSql(self::MODULE_ID);
		$names = implode(', ', array_map(
			static fn (string $name): string => "'" . $sqlHelper->forSql($name) . "'",
			$optionNames,
		));

		try
		{
			$rows = $connection->query(
				"SELECT NAME FROM b_option_site WHERE MODULE_ID = '{$moduleId}' AND NAME IN ({$names})",
			);
			$options = [];
			while ($row = $rows->fetch())
			{
				$options[$row['NAME']] = true;
			}

			return $options;
		}
		catch (SqlQueryException $exception)
		{
			// A failed SELECT alone does not prove the optional table is absent.
			if (!$connection->isTableExists('b_option_site'))
			{
				return [];
			}

			throw $exception;
		}
	}

	/**
	 * @param string[] $flagClasses
	 * @return string[]
	 */
	private static function getFlagsWithoutRecord(array $flagClasses): array
	{
		$stored = [];
		$rows = FeatureFlagTable::query()
			->setSelect(['CODE'])
			->whereIn('CODE', $flagClasses)
			->exec()
		;
		while ($row = $rows->fetch())
		{
			$stored[$row['CODE']] = true;
		}

		return array_values(array_filter(
			$flagClasses,
			static fn (string $flagClass): bool => !isset($stored[$flagClass]),
		));
	}

	private static function isMechanismAvailable(): bool
	{
		return class_exists(Feature::class)
			&& class_exists(AbstractFlag::class)
			&& class_exists(FeatureFlagTable::class);
	}
}
