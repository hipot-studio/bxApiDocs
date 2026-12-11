<?php

namespace Bitrix\BIConnector\Access\Update;

use Bitrix\BIConnector\Access\Install\TableGroupBindingInstaller;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

/**
 * One-shot converter of an update: gives the bindings written before SORT the order of the map and takes the
 * requisites out of the user tables group for CRM, see TableGroupBindingInstaller::normalizeSystemGroups().
 *
 * Registered with addIfModuleExists(), so a module removed with its data kept is normalized on its next
 * installation. The agent stays in the schedule until the run succeeds; the run is reentrant and marks its success,
 * so a repeated pass changes nothing twice.
 */
final class SystemTableGroupNormalizeAgent
{
	public const AGENT_NAME = 'Bitrix\\BIConnector\\Access\\Update\\SystemTableGroupNormalizeAgent::run();';

	/**
	 * @return string Own name to stay in the schedule, an empty string to be removed from it.
	 */
	public static function run(): string
	{
		if (!Loader::includeModule('biconnector'))
		{
			return self::AGENT_NAME;
		}

		return self::getNextCall(TableGroupBindingInstaller::normalizeSystemGroups());
	}

	/**
	 * @param Result $normalizeResult Result of TableGroupBindingInstaller::normalizeSystemGroups().
	 *
	 * @return string Own name while the run failed, an empty string once it succeeded.
	 */
	public static function getNextCall(Result $normalizeResult): string
	{
		// The installer writes its own failure to the log, so it is not repeated here.
		return $normalizeResult->isSuccess() ? '' : self::AGENT_NAME;
	}
}
