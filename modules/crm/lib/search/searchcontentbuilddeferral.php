<?php

namespace Bitrix\Crm\Search;

use Bitrix\Main\Application;

/**
 * Builds the search index of a record once for a save that asks for it more than once: a save of a lead with its
 * address asks the operation, the address of the lead and the module location for it, the first of them before the
 * address is registered. While a save runs here, the builds of the records of its entity type wait, and each record
 * is built once after the save.
 *
 * @internal
 */
final class SearchContentBuildDeferral
{
	/** @var array<int, array<int, array>> entity type => the records whose build waits => the options asked */
	private static array $waiting = [];

	/**
	 * @return mixed what the save returns
	 */
	public static function run(int $entityTypeId, \Closure $save): mixed
	{
		if (isset(self::$waiting[$entityTypeId]))
		{
			return $save();
		}

		self::$waiting[$entityTypeId] = [];
		$isSaved = false;
		try
		{
			$result = $save();
			$isSaved = true;
		}
		finally
		{
			$failure = self::buildTheWaiting($entityTypeId, $isSaved);
		}

		if ($failure !== null)
		{
			throw $failure;
		}

		return $result;
	}

	/**
	 * Builds every record that waits, whichever of the builds fails. The failure of a build is the one to throw once
	 * the save has succeeded; the failure of the save stays the one thrown otherwise, and the rest are logged.
	 */
	private static function buildTheWaiting(int $entityTypeId, bool $isSaved): ?\Throwable
	{
		$waiting = self::$waiting[$entityTypeId];
		unset(self::$waiting[$entityTypeId]);

		$failure = null;
		$builder = null;
		foreach ($waiting as $entityId => $options)
		{
			try
			{
				$builder ??= SearchContentBuilderFactory::create($entityTypeId);
				$builder->build($entityId, $options);
			}
			catch (\Throwable $error)
			{
				if ($isSaved && $failure === null)
				{
					$failure = $error;
				}
				else
				{
					Application::getInstance()->getExceptionHandler()->writeToLog($error);
				}
			}
		}

		return $failure;
	}

	/**
	 * Whether the build of the record waits for the end of a save; the record is remembered then, with the options
	 * every build asked for it shares.
	 */
	public static function postpones(int $entityTypeId, int $entityId, array $options): bool
	{
		if (!isset(self::$waiting[$entityTypeId]))
		{
			return false;
		}

		$asked = self::$waiting[$entityTypeId][$entityId] ?? null;
		self::$waiting[$entityTypeId][$entityId] = $asked === null ? $options : array_intersect_assoc($asked, $options);

		return true;
	}
}
