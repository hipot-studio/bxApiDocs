<?php

namespace Bitrix\BIConnector\Access\Install;

use Bitrix\BIConnector\Access\Service\TableGroupService;
use Bitrix\BIConnector\Access\TableGroup\SystemTableGroupMap;
use Bitrix\BIConnector\Access\TableGroup\TableGroupBindingTable;
use Bitrix\BIConnector\Access\TableGroup\TableGroupTable;
use Bitrix\BIConnector\ExternalSource\SupersetServiceIntegration;
use Bitrix\BIConnector\Superset\Logger\Logger;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Puts every table of the catalog into a group: the ones the map declares into their own group,
 * the rest into the user tables group.
 *
 * Only a code that has no binding at all is arranged. A code bound anywhere is already arranged -
 * by an earlier run or by a person - and is left alone, addition included. That single rule covers
 * three requirements at once: the run repeats without changing anything, an interrupted run is
 * finished by the next call, and a deliberate edit of the composition is never undone. A run that
 * brought the group to the composition the map declares would satisfy the first two and break the
 * third: the release that adds one dataset would resurrect the table an administrator has taken out.
 *
 * The catalog is read fresh rather than kept: the kept list feeds reading, where a stale answer
 * errs towards refusal, while here it would err towards writing. An empty catalog is a refusal,
 * not an empty portal: the list is built by the data source events of other modules, so an empty
 * answer means nobody supplied sources on this hit as often as it means there are no tables.
 *
 * The run is not wrapped into a transaction as a whole, and nothing here deletes - with the one
 * exception of normalizeSystemGroups(), which takes a requisite out of the user tables group when it
 * moves the requisite to CRM.
 *
 * Nothing here is allowed to break the caller either: the run stands inside the installation of the
 * access subsystem and inside an agent, and the catalog it reads is built by the data source events
 * of other modules, where a failure of any supplier arrives here as an exception. So every failure
 * ends in the result and in the module log, and the roles that are installed after this run are
 * installed anyway.
 */
final class TableGroupBindingInstaller
{
	public const ERROR_NO_USER_TABLES_GROUP = 'BICONNECTOR_TABLE_GROUP_BINDING_NO_USER_TABLES_GROUP';
	public const ERROR_NO_SYSTEM_GROUP = 'BICONNECTOR_TABLE_GROUP_BINDING_NO_SYSTEM_GROUP';
	public const ERROR_EMPTY_CATALOG = 'BICONNECTOR_TABLE_GROUP_BINDING_EMPTY_CATALOG';
	public const ERROR_FAILED = 'BICONNECTOR_TABLE_GROUP_BINDING_FAILED';

	private const LOG_SOURCE = 'table_group_binding_install';

	/**
	 * Set once normalizeSystemGroups() has succeeded. The bindings cannot tell it themselves: a table bound before
	 * the first run gets a non-zero SORT, and a group with it would pass for normalized.
	 */
	public const NORMALIZED_OPTION = '~system_table_groups_normalized';

	/**
	 * Whether normalizeSystemGroups() moves the requisites out of the user tables group. A switch rather
	 * than a deletion: the move is a decision about the composition the administrators of the portals
	 * could have made by hand, and it is the one part of the run that may have to be turned off.
	 */
	private const MOVES_REQUISITES_TO_CRM = true;

	/**
	 * The requisites the CRM group declares since they were placed in the map, in the order of the map.
	 */
	private const REQUISITE_CODES = [
		'crm_requisite',
		'crm_requisite_uf',
		'crm_bank_detail',
		'crm_requisite_preset',
	];

	public static function install(): Result
	{
		try
		{
			return self::arrange();
		}
		catch (\Throwable $exception)
		{
			return self::fail(new Result(), new Error($exception->getMessage(), self::ERROR_FAILED));
		}
	}

	/**
	 * Binds the tables of a release to a system group by the code of the group, without the catalog.
	 *
	 * Meant for the updater of a release that ships a table: the table is named in the map, and this
	 * call delivers the binding to the portals that are already arranged. The catalog is not read -
	 * the group of the table is known in advance, and a table bound before it appears joins its group
	 * at that moment. The same rule as in install() holds: a code that has a binding to any group is
	 * left alone, so a repeated call writes nothing and a table an administrator has moved stays put.
	 *
	 * The system groups are created by TableGroupInstaller, which has to stand earlier in the updater.
	 *
	 * @param string $groupCode Code of the system group, one of the SystemTableGroupMap::GROUP_* values.
	 * @param string[] $tableCodes Exact codes of the tables.
	 *
	 * @return Result Data: ['addedCodes' => string[]].
	 */
	public static function bindToSystemGroup(string $groupCode, array $tableCodes): Result
	{
		try
		{
			$result = new Result();

			$groupId = (int)(self::getSystemGroupIds()[$groupCode] ?? 0);
			if ($groupId <= 0)
			{
				return self::fail($result, new Error(
					"The system table group {$groupCode} does not exist.",
					self::ERROR_NO_SYSTEM_GROUP,
				));
			}

			$unboundCodes = array_values(array_diff($tableCodes, self::getBoundCodes()));
			if (empty($unboundCodes))
			{
				return $result->setData(['addedCodes' => []]);
			}

			$addResult = TableGroupService::addGroupBindings($groupId, $unboundCodes);
			if (!$addResult->isSuccess())
			{
				return self::fail($result, ...$addResult->getErrors());
			}

			return $result->setData(['addedCodes' => $addResult->getData()['addedCodes'] ?? []]);
		}
		catch (\Throwable $exception)
		{
			return self::fail(new Result(), new Error($exception->getMessage(), self::ERROR_FAILED));
		}
	}

	/**
	 * Brings the portals arranged before the order of the tables existed to the order of the map.
	 *
	 * Two steps, both for the updater. First the requisites: a portal arranged before they had a place in
	 * the map holds them in the user tables group, and a requisite bound there and not bound to CRM moves
	 * to CRM. Then the order: in every group with a binding of SORT = 0 - the value the column got
	 * when it appeared - the codes of the map take their places in the order of the map, and the rest
	 * follow in the order they were bound. The move goes first, so a requisite moved into a group that is
	 * not sorted yet takes its place of the map instead of the end.
	 *
	 * A successful run is marked with an option, and a marked portal is left alone: a requisite an administrator
	 * puts back to the user tables afterwards stays there. Until then the run repeats without changing anything
	 * twice: a requisite bound to CRM is not moved, and only a group with a zero SORT is sorted - a table bound
	 * after the release appends with a non-zero one, and a person ordering a group writes every SORT. Each group
	 * is written in its own transaction, so an interrupted run leaves no group half sorted.
	 *
	 * @return Result Data: ['movedCodes' => string[], 'sortedGroupIds' => int[]].
	 */
	public static function normalizeSystemGroups(): Result
	{
		try
		{
			$result = new Result();
			if (Option::get('biconnector', self::NORMALIZED_OPTION, 'N') === 'Y')
			{
				return $result->setData(['movedCodes' => [], 'sortedGroupIds' => []]);
			}

			$movedCodes = self::MOVES_REQUISITES_TO_CRM ? self::moveRequisitesToCrm() : [];
			$sortedGroupIds = self::sortUnsortedGroups($result);

			if (!empty($movedCodes) || !empty($sortedGroupIds))
			{
				TableGroupService::resetGroupCaches();
			}

			if ($result->isSuccess())
			{
				Option::set('biconnector', self::NORMALIZED_OPTION, 'Y');
			}
			else
			{
				Logger::logErrors($result->getErrors(), ['source' => self::LOG_SOURCE]);
			}

			return $result->setData([
				'movedCodes' => $movedCodes,
				'sortedGroupIds' => $sortedGroupIds,
			]);
		}
		catch (\Throwable $exception)
		{
			return self::fail(new Result(), new Error($exception->getMessage(), self::ERROR_FAILED));
		}
	}

	/**
	 * @return string[] The codes moved to CRM.
	 */
	private static function moveRequisitesToCrm(): array
	{
		$groupIdByCode = self::getSystemGroupIds();
		$crmGroupId = (int)($groupIdByCode[SystemTableGroupMap::GROUP_CRM] ?? 0);
		$userTablesGroupId = (int)($groupIdByCode[SystemTableGroupMap::getUserTablesGroupCode()] ?? 0);
		if ($crmGroupId <= 0 || $userTablesGroupId <= 0)
		{
			return [];
		}

		$rows = TableGroupBindingTable::getList([
			'select' => ['GROUP_ID', 'TABLE_CODE'],
			'filter' => [
				'@TABLE_CODE' => self::REQUISITE_CODES,
				'@GROUP_ID' => [$crmGroupId, $userTablesGroupId],
			],
		])->fetchAll();

		$groupIdsByCode = [];
		foreach ($rows as $row)
		{
			$groupIdsByCode[$row['TABLE_CODE']][] = (int)$row['GROUP_ID'];
		}

		$codesToMove = [];
		foreach (self::REQUISITE_CODES as $tableCode)
		{
			$groupIds = $groupIdsByCode[$tableCode] ?? [];
			if (in_array($userTablesGroupId, $groupIds, true) && !in_array($crmGroupId, $groupIds, true))
			{
				$codesToMove[] = $tableCode;
			}
		}

		if (empty($codesToMove))
		{
			return [];
		}

		if (!self::hasUnsortedBinding($crmGroupId))
		{
			$newRows = TableGroupService::buildBindingRows($crmGroupId, $codesToMove);
		}
		else
		{
			// SORT = 0 leaves the place to the sorting that follows, which puts the code where the map does.
			$newRows = [];
			foreach ($codesToMove as $tableCode)
			{
				$newRows[] = [
					'GROUP_ID' => $crmGroupId,
					'TABLE_CODE' => $tableCode,
					'SORT' => 0,
				];
			}
		}

		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$addResult = TableGroupBindingTable::addMulti($newRows, true);
			if (!$addResult->isSuccess())
			{
				throw new \RuntimeException(implode('; ', $addResult->getErrorMessages()));
			}

			TableGroupBindingTable::deleteByFilter([
				'=GROUP_ID' => $userTablesGroupId,
				'@TABLE_CODE' => $codesToMove,
			]);

			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			self::rollback();

			throw $exception;
		}

		return $codesToMove;
	}

	private static function hasUnsortedBinding(int $groupId): bool
	{
		return (bool)TableGroupBindingTable::getList([
			'select' => ['ID'],
			'filter' => [
				'=GROUP_ID' => $groupId,
				'=SORT' => 0,
			],
			'limit' => 1,
		])->fetch();
	}

	/**
	 * @return int[] Ids of the groups the run has sorted.
	 */
	private static function sortUnsortedGroups(Result $result): array
	{
		$rowsByGroupId = [];
		$rows = TableGroupBindingTable::getList([
			'select' => ['ID', 'GROUP_ID', 'TABLE_CODE', 'SORT'],
			'order' => ['ID' => 'ASC'],
		])->fetchAll();
		foreach ($rows as $row)
		{
			$rowsByGroupId[(int)$row['GROUP_ID']][] = $row;
		}

		$unsortedGroupIds = [];
		foreach ($rowsByGroupId as $groupId => $groupRows)
		{
			if (!empty(array_filter($groupRows, static fn(array $row): bool => (int)$row['SORT'] === 0)))
			{
				$unsortedGroupIds[] = $groupId;
			}
		}

		if (empty($unsortedGroupIds))
		{
			return [];
		}

		// Read only when some group needs it: the map costs queries to the crm module and to the datasets.
		$map = SystemTableGroupMap::getMap();
		$systemGroupCodeById = array_flip(self::getSystemGroupIds());

		$sortedGroupIds = [];
		foreach ($unsortedGroupIds as $groupId)
		{
			$groupCode = $systemGroupCodeById[$groupId] ?? null;
			$mapCodes = $groupCode === null ? [] : ($map[$groupCode] ?? []);

			try
			{
				self::writeMapOrder($rowsByGroupId[$groupId], $mapCodes);
				$sortedGroupIds[] = $groupId;
			}
			catch (\Throwable $exception)
			{
				$result->addError(new Error(
					"The tables of the group {$groupId} are not sorted: {$exception->getMessage()}",
					self::ERROR_FAILED,
				));
			}
		}

		return $sortedGroupIds;
	}

	/**
	 * @param array[] $groupRows Binding rows of one group in the order of their ids.
	 * @param string[] $mapCodes Codes the map declares in the group, in the order of the map.
	 */
	private static function writeMapOrder(array $groupRows, array $mapCodes): void
	{
		$positionByCode = array_flip(array_values(array_unique($mapCodes)));

		// The sort is stable, so the codes outside the map keep the order of their ids.
		usort(
			$groupRows,
			static fn(array $left, array $right): int =>
				($positionByCode[$left['TABLE_CODE']] ?? PHP_INT_MAX)
				<=> ($positionByCode[$right['TABLE_CODE']] ?? PHP_INT_MAX),
		);

		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			foreach ($groupRows as $index => $row)
			{
				$updateResult = TableGroupBindingTable::update(
					(int)$row['ID'],
					['SORT' => TableGroupBindingTable::SORT_STEP * ($index + 1)],
				);
				if (!$updateResult->isSuccess())
				{
					throw new \RuntimeException(implode('; ', $updateResult->getErrorMessages()));
				}
			}

			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			self::rollback();

			throw $exception;
		}
	}

	private static function rollback(): void
	{
		try
		{
			Application::getConnection()->rollbackTransaction();
		}
		catch (TransactionException)
		{
		}
	}

	private static function arrange(): Result
	{
		$result = new Result();

		$groupIdByCode = self::getSystemGroupIds();
		$userTablesGroupId = (int)($groupIdByCode[SystemTableGroupMap::getUserTablesGroupCode()] ?? 0);
		if ($userTablesGroupId <= 0)
		{
			// Groups are created by TableGroupInstaller, which stands earlier in the updater. Without
			// the user tables group the run would arrange the declared part and leave the rest homeless.
			return self::fail($result, new Error(
				'The user tables group does not exist.',
				self::ERROR_NO_USER_TABLES_GROUP,
			));
		}

		$catalogCodes = SupersetServiceIntegration::getTableList();
		if (empty($catalogCodes))
		{
			return self::fail($result, new Error(
				'The table catalog answered with an empty list.',
				self::ERROR_EMPTY_CATALOG,
			));
		}

		// Taken once, before the first write: a code bound during this very run must not change the
		// answer to "was it already arranged".
		$boundCodes = self::getBoundCodes();

		$map = SystemTableGroupMap::getMap();
		$declaredCodes = [];

		foreach ($map as $groupCode => $groupTableCodes)
		{
			$declaredCodes = array_merge($declaredCodes, $groupTableCodes);

			$groupId = (int)($groupIdByCode[$groupCode] ?? 0);
			if ($groupId <= 0)
			{
				$result->addError(new Error(
					"The system table group {$groupCode} does not exist.",
					self::ERROR_NO_SYSTEM_GROUP,
				));

				continue;
			}

			// A declared code absent from the catalog is bound as well: the table it names is
			// conditional, and bound in advance it joins the group at the moment it appears instead
			// of falling into the user tables group and breaking the coverage.
			self::addBindings($result, $groupId, array_diff($groupTableCodes, $boundCodes));
		}

		$userTablesCodes = array_diff($catalogCodes, $declaredCodes, $boundCodes);
		self::addBindings($result, $userTablesGroupId, $userTablesCodes);

		if (!$result->isSuccess())
		{
			// Every caller of the run is a lifecycle point that ignores the result, so without the
			// log the portal keeps silent about being left without the composition.
			Logger::logErrors($result->getErrors(), ['source' => self::LOG_SOURCE]);
		}

		return $result;
	}

	/**
	 * @return array<string, int> Group id by group code.
	 */
	private static function getSystemGroupIds(): array
	{
		$rows = TableGroupTable::getList([
			'select' => ['ID', 'CODE'],
			'filter' => ['=TYPE' => TableGroupTable::GROUP_TYPE_SYSTEM],
		])->fetchAll();

		return array_map('intval', array_column($rows, 'ID', 'CODE'));
	}

	/**
	 * @return string[] Codes that have a binding to any group, custom groups included.
	 */
	private static function getBoundCodes(): array
	{
		$rows = TableGroupBindingTable::getList([
			'select' => ['TABLE_CODE'],
			'group' => ['TABLE_CODE'],
		])->fetchAll();

		return array_column($rows, 'TABLE_CODE');
	}

	private static function addBindings(Result $result, int $groupId, array $tableCodes): void
	{
		if (empty($tableCodes))
		{
			return;
		}

		$addResult = TableGroupService::addGroupBindings($groupId, array_values($tableCodes));
		if (!$addResult->isSuccess())
		{
			$result->addErrors($addResult->getErrors());
		}
	}

	private static function fail(Result $result, Error ...$errors): Result
	{
		$result->addErrors($errors);
		Logger::logErrors($result->getErrors(), ['source' => self::LOG_SOURCE]);

		return $result;
	}
}
