<?php

namespace Bitrix\BIConnector\Internal\Services\TableCell;

use Bitrix\BIConnector\Access\Permission\PermissionDictionary;
use Bitrix\BIConnector\Access\Permission\PermissionTable;
use Bitrix\BIConnector\Access\Role\RoleUtil;
use Bitrix\BIConnector\Access\TableGroup\TableGroupBindingTable;
use Bitrix\BIConnector\Internal\Model\RowRuleTable;
use Bitrix\BIConnector\Public\Command\TableCell\CellRuleChange;
use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

/**
 * Writes the links of the cells of roles and tables to row rules: the TR<code> rows of a role in the permission
 * table, one row per rule with the id of the rule as its value.
 *
 * Every set replaces the whole set of its cell. The permission table has no unique key on a role and a permission,
 * so the service keeps the rows unique itself: ids are collapsed, and the set is replaced under the lock of the role.
 *
 * Opens no transaction and resets no cache: the caller holds the transaction and notifies after its commit.
 */
final class CellRuleService
{
	public const ERROR_RULE_LIMIT = 'BICONNECTOR_TABLE_CELL_RULE_LIMIT';
	public const ERROR_RULE_FOREIGN_TABLE = 'BICONNECTOR_TABLE_CELL_RULE_FOREIGN_TABLE';
	public const ERROR_RULE_NOT_FOUND = 'BICONNECTOR_TABLE_CELL_RULE_NOT_FOUND';
	public const ERROR_RULE_INVALID = 'BICONNECTOR_TABLE_CELL_RULE_INVALID';
	public const ERROR_ROLE_NOT_FOUND = TableCellService::ERROR_ROLE_NOT_FOUND;
	public const ERROR_TABLE_WITHOUT_GROUP = TableCellService::ERROR_TABLE_WITHOUT_GROUP;

	public const MAX_RULES_PER_CELL = 10;

	private const MAX_TABLE_CODE_LENGTH = 250;

	private const DELETE_CHUNK_SIZE = 500;

	/**
	 * @var array<int, string|null> Table code by id of every rule looked for under lock; null - the rule is absent.
	 */
	private array $lockedRules = [];

	private readonly RoleLocker $roleLocker;

	/**
	 * @param RoleLocker|null $roleLocker The locker of the transaction, shared with the cells of the same save.
	 */
	public function __construct(?RoleLocker $roleLocker = null)
	{
		$this->roleLocker = $roleLocker ?? new RoleLocker();
	}

	/**
	 * Turns the tableRules of a role element of the matrix payload into changes.
	 *
	 * @param int $roleId Id of the role the cells belong to, the real one after the role is saved.
	 * @param mixed $tableRules array<string, int[]>: the whole set of rules of every cell sent.
	 *
	 * @return Result Data: ['changes' => CellRuleChange[]], ids collapsed and ascending.
	 */
	public function collectFromPayload(int $roleId, mixed $tableRules): Result
	{
		$result = new Result();

		if (!is_array($tableRules))
		{
			return $result->addError($this->createInvalidError($roleId, null));
		}

		$changes = [];
		foreach ($tableRules as $tableCode => $ruleIds)
		{
			// an array key made of digits arrives as an integer
			$tableCode = (string)$tableCode;
			if (!$this->isValidTableCode($tableCode) || !is_array($ruleIds))
			{
				return $result->addError($this->createInvalidError($roleId, $tableCode));
			}

			$normalized = [];
			foreach ($ruleIds as $ruleId)
			{
				$ruleId = $this->normalizeRuleId($ruleId);
				if ($ruleId === null)
				{
					return $result->addError($this->createInvalidError($roleId, $tableCode));
				}

				$normalized[$ruleId] = $ruleId;
			}
			sort($normalized);

			$changes[] = new CellRuleChange($roleId, $tableCode, $normalized);
		}

		return $result->setData(['changes' => $changes]);
	}

	/**
	 * Ids of the rules the tableRules of the role elements refer to, to lock them before anything is written.
	 * The format is not checked here: what is no id is skipped and refused later by collectFromPayload.
	 *
	 * @param array $permissionSettings Role elements of the matrix payload.
	 *
	 * @return int[]
	 */
	public function collectRuleIds(array $permissionSettings): array
	{
		$ids = [];
		foreach ($permissionSettings as $setting)
		{
			if (!is_array($setting) || !is_array($setting['tableRules'] ?? null))
			{
				continue;
			}

			foreach ($setting['tableRules'] as $ruleIds)
			{
				if (!is_array($ruleIds))
				{
					continue;
				}

				foreach ($ruleIds as $ruleId)
				{
					$ruleId = $this->normalizeRuleId($ruleId);
					if ($ruleId !== null)
					{
						$ids[$ruleId] = $ruleId;
					}
				}
			}
		}

		sort($ids);

		return $ids;
	}

	/**
	 * Locks the rows of the rules till the end of the transaction of the caller, in ascending order of ids,
	 * so a rule cannot be deleted while a link to it is being written. Rules locked before are not asked again.
	 *
	 * @param int[] $ruleIds
	 */
	public function lockRules(array $ruleIds): void
	{
		$ids = [];
		foreach ($ruleIds as $ruleId)
		{
			$ruleId = (int)$ruleId;
			if ($ruleId > 0 && !array_key_exists($ruleId, $this->lockedRules))
			{
				$ids[$ruleId] = $ruleId;
			}
		}

		if (empty($ids))
		{
			return;
		}

		sort($ids);
		foreach ($ids as $ruleId)
		{
			$this->lockedRules[$ruleId] = null;
		}

		$rows = Application::getConnection()->query(
			'SELECT ID, TABLE_CODE FROM ' . RowRuleTable::getTableName()
			. ' WHERE ID IN (' . implode(', ', $ids) . ') ORDER BY ID FOR UPDATE'
		);
		while ($row = $rows->fetch())
		{
			$this->lockedRules[(int)$row['ID']] = (string)$row['TABLE_CODE'];
		}
	}

	/**
	 * Checks every change and only then writes them: the first refusal leaves every cell as it was.
	 *
	 * @param CellRuleChange[] $changes
	 *
	 * @return Result Data: ['isChanged' => bool] - whether any row was deleted or inserted.
	 */
	public function save(array $changes): Result
	{
		$result = new Result();

		$checkResult = $this->check($changes);
		if (!$checkResult->isSuccess())
		{
			return $result->addErrors($checkResult->getErrors());
		}

		return $result->setData(['isChanged' => $this->write($changes)]);
	}

	/**
	 * Deletes the links of the cells of the tables in every role; the rules themselves stay.
	 *
	 * @param string[] $tableCodes
	 *
	 * @return int Number of deleted rows.
	 */
	public function deleteByTableCodes(array $tableCodes): int
	{
		$permissionIds = [];
		foreach ($tableCodes as $tableCode)
		{
			$tableCode = (string)$tableCode;
			if ($tableCode !== '')
			{
				$permissionId = PermissionDictionary::getTableRulePermissionId($tableCode);
				$permissionIds[$permissionId] = $permissionId;
			}
		}

		if (empty($permissionIds))
		{
			return 0;
		}

		PermissionTable::deleteList(['@PERMISSION_ID' => array_values($permissionIds)]);

		return (int)Application::getConnection()->getAffectedRowsCount();
	}

	/**
	 * Deletes the given links to the rule by their ids: a deletion by the rule would scan and lock the links of every
	 * rule, VALUE has no index. The caller holds the lock of the rule, so no other link to it appears meanwhile.
	 *
	 * @param int[] $linkIds
	 *
	 * @return int Number of deleted rows.
	 */
	public function deleteLinks(int $ruleId, array $linkIds): int
	{
		$ids = [];
		foreach ($linkIds as $linkId)
		{
			$linkId = (int)$linkId;
			if ($linkId > 0)
			{
				$ids[$linkId] = $linkId;
			}
		}

		if ($ruleId <= 0 || empty($ids))
		{
			return 0;
		}

		PermissionTable::deleteList([
			'@ID' => array_values($ids),
			'%=PERMISSION_ID' => PermissionDictionary::getTableRulePermissionId('') . '%',
			'=VALUE' => $ruleId,
		]);

		return (int)Application::getConnection()->getAffectedRowsCount();
	}

	/**
	 * Deletes the links to the rules in every cell of every role.
	 *
	 * @param int[] $ruleIds
	 *
	 * @return int Number of deleted rows.
	 */
	public function deleteByRuleIds(array $ruleIds): int
	{
		$ids = [];
		foreach ($ruleIds as $ruleId)
		{
			$ruleId = (int)$ruleId;
			if ($ruleId > 0)
			{
				$ids[$ruleId] = $ruleId;
			}
		}

		if (empty($ids))
		{
			return 0;
		}

		PermissionTable::deleteList([
			'%=PERMISSION_ID' => PermissionDictionary::getTableRulePermissionId('') . '%',
			'@VALUE' => array_values($ids),
		]);

		return (int)Application::getConnection()->getAffectedRowsCount();
	}

	/**
	 * @param array $changes
	 *
	 * @return Result The first refusal: invalid data, then the limit, then a missing role, then a missing rule,
	 * then a rule of another table, then a table in no group.
	 */
	private function check(array $changes): Result
	{
		$result = new Result();

		$pairs = [];
		foreach ($changes as $change)
		{
			if (!$change instanceof CellRuleChange)
			{
				return $result->addError($this->createInvalidError(null, null));
			}

			if (
				$change->roleId <= 0
				|| !$this->isValidTableCode($change->tableCode)
				|| isset($pairs[$change->roleId][$change->tableCode])
				|| !$this->areValidRuleIds($change->ruleIds)
			)
			{
				return $result->addError($this->createInvalidError($change->roleId, $change->tableCode));
			}

			$pairs[$change->roleId][$change->tableCode] = true;
		}

		foreach ($changes as $change)
		{
			if (count(array_unique($change->ruleIds)) > self::MAX_RULES_PER_CELL)
			{
				return $result->addError($this->createError(
					'BICONNECTOR_TABLE_CELL_RULE_ERROR_LIMIT',
					self::ERROR_RULE_LIMIT,
					$change,
					null,
				));
			}
		}

		if (empty($changes))
		{
			return $result;
		}

		// the order of the locks of the save of the roles: the rules first, then the roles, then the rows
		$this->lockRules(array_merge(...array_map(
			static fn(CellRuleChange $change): array => $change->ruleIds,
			$changes,
		)));

		$missingRoleId = $this->lockRolesAndFindMissing($changes);
		if ($missingRoleId !== null)
		{
			return $result->addError(new UserFacingError(
				(string)Loc::getMessage('BICONNECTOR_TABLE_CELL_RULE_ERROR_ROLE_NOT_FOUND'),
				self::ERROR_ROLE_NOT_FOUND,
				['roleId' => $missingRoleId, 'tableCode' => null, 'ruleId' => null],
			));
		}

		foreach ($changes as $change)
		{
			foreach ($change->ruleIds as $ruleId)
			{
				$tableCode = $this->lockedRules[(int)$ruleId] ?? null;
				if ($tableCode === null)
				{
					return $result->addError($this->createError(
						'BICONNECTOR_TABLE_CELL_RULE_ERROR_NOT_FOUND',
						self::ERROR_RULE_NOT_FOUND,
						$change,
						(int)$ruleId,
					));
				}

				if ($tableCode !== $change->tableCode)
				{
					return $result->addError($this->createError(
						'BICONNECTOR_TABLE_CELL_RULE_ERROR_FOREIGN_TABLE',
						self::ERROR_RULE_FOREIGN_TABLE,
						$change,
						(int)$ruleId,
					));
				}
			}
		}

		$unboundChange = $this->findLinksOfUnboundTable($changes);
		if ($unboundChange !== null)
		{
			return $result->addError($this->createError(
				'BICONNECTOR_TABLE_CELL_RULE_ERROR_TABLE_WITHOUT_GROUP',
				self::ERROR_TABLE_WITHOUT_GROUP,
				$unboundChange,
				null,
			));
		}

		return $result;
	}

	/**
	 * A table in no group is not drawn in the matrix, so links of its cell would be stored out of sight. The cell
	 * may inherit its rights, the check is for the links themselves; clearing the links needs no group.
	 * The bindings are read after the caller has written them inside its transaction.
	 *
	 * @param CellRuleChange[] $changes Changes with valid data.
	 */
	private function findLinksOfUnboundTable(array $changes): ?CellRuleChange
	{
		$withLinks = array_values(array_filter(
			$changes,
			static fn(CellRuleChange $change): bool => !empty($change->ruleIds),
		));
		if (empty($withLinks))
		{
			return null;
		}

		$boundCodes = [];
		$rows = TableGroupBindingTable::getList([
			'select' => ['TABLE_CODE'],
			'filter' => ['@TABLE_CODE' => array_values(array_unique(array_map(
				static fn(CellRuleChange $change): string => $change->tableCode,
				$withLinks,
			)))],
		]);
		while ($row = $rows->fetch())
		{
			$boundCodes[(string)$row['TABLE_CODE']] = true;
		}

		foreach ($withLinks as $change)
		{
			if (!isset($boundCodes[$change->tableCode]))
			{
				return $change;
			}
		}

		return null;
	}

	/**
	 * Locks the roles before their current links are read, see RoleLocker.
	 *
	 * @param CellRuleChange[] $changes
	 *
	 * @return int|null Id of the first role that does not exist.
	 */
	private function lockRolesAndFindMissing(array $changes): ?int
	{
		return $this->roleLocker->lockAndFindMissing(array_map(
			static fn(CellRuleChange $change): int => $change->roleId,
			$changes,
		));
	}

	/**
	 * @param CellRuleChange[] $changes Checked changes.
	 *
	 * @return bool Whether any row was deleted or inserted.
	 */
	private function write(array $changes): bool
	{
		if (empty($changes))
		{
			return false;
		}

		$storedRuleIds = $this->fetchStoredRuleIds($changes);

		$isChanged = false;
		$rows = [];
		$deletedIdsByRole = [];
		foreach ($changes as $change)
		{
			$permissionId = PermissionDictionary::getTableRulePermissionId($change->tableCode);
			$stored = $storedRuleIds[$change->roleId][$permissionId] ?? [];
			$requested = array_values(array_unique(array_map('intval', $change->ruleIds)));
			sort($stored);
			sort($requested);

			if ($stored === $requested)
			{
				continue;
			}

			if (!empty($stored))
			{
				$deletedIdsByRole[$change->roleId][$permissionId] = $permissionId;
			}

			foreach ($requested as $ruleId)
			{
				$rows[] = [
					'ROLE_ID' => $change->roleId,
					'PERMISSION_ID' => $permissionId,
					'VALUE' => $ruleId,
				];
			}

			$isChanged = true;
		}

		foreach ($deletedIdsByRole as $roleId => $permissionIds)
		{
			foreach (array_chunk(array_values($permissionIds), self::DELETE_CHUNK_SIZE) as $chunk)
			{
				PermissionTable::deleteList([
					'=ROLE_ID' => $roleId,
					'@PERMISSION_ID' => $chunk,
				]);
			}
		}

		RoleUtil::insertPermissions($rows);

		return $isChanged;
	}

	/**
	 * Duplicated rows of one rule are kept as they are, so a set with duplicates never equals a requested one.
	 *
	 * The read is a locking one: under REPEATABLE READ a plain read would answer from the snapshot of the save,
	 * taken before the role was locked, and miss the links another save committed meanwhile.
	 *
	 * @param CellRuleChange[] $changes
	 *
	 * @return array<int, array<string, int[]>> Values of the stored rows by role and permission id.
	 */
	private function fetchStoredRuleIds(array $changes): array
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();

		$roleIds = [];
		$permissionIds = [];
		foreach ($changes as $change)
		{
			$roleIds[$change->roleId] = $change->roleId;
			$permissionId = PermissionDictionary::getTableRulePermissionId($change->tableCode);
			$permissionIds[$permissionId] = "'" . $helper->forSql($permissionId) . "'";
		}
		sort($roleIds);

		$rows = $connection->query(
			'SELECT ROLE_ID, PERMISSION_ID, VALUE FROM ' . PermissionTable::getTableName()
			. ' WHERE ROLE_ID IN (' . implode(', ', $roleIds) . ')'
			. ' AND PERMISSION_ID IN (' . implode(', ', $permissionIds) . ')'
			. ' ORDER BY ID FOR UPDATE'
		);

		$values = [];
		while ($row = $rows->fetch())
		{
			$values[(int)$row['ROLE_ID']][(string)$row['PERMISSION_ID']][] = (int)$row['VALUE'];
		}

		return $values;
	}

	private function isValidTableCode(string $tableCode): bool
	{
		return $tableCode !== '' && mb_strlen($tableCode) <= self::MAX_TABLE_CODE_LENGTH;
	}

	private function areValidRuleIds(mixed $ruleIds): bool
	{
		if (!is_array($ruleIds))
		{
			return false;
		}

		foreach ($ruleIds as $ruleId)
		{
			if (!is_int($ruleId) || $ruleId <= 0)
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @return int|null The id of a rule: a positive integer or a string of its digits; null for anything else.
	 */
	private function normalizeRuleId(mixed $ruleId): ?int
	{
		if (is_int($ruleId))
		{
			return $ruleId > 0 ? $ruleId : null;
		}

		if (is_string($ruleId) && preg_match('/^[1-9][0-9]*$/D', $ruleId) === 1)
		{
			$id = (int)$ruleId;

			return (string)$id === $ruleId ? $id : null;
		}

		return null;
	}

	private function createError(string $phraseId, string $code, CellRuleChange $change, ?int $ruleId): UserFacingError
	{
		return new UserFacingError(
			(string)Loc::getMessage($phraseId, [
				'#TABLE#' => htmlspecialcharsbx($change->tableCode),
				'#LIMIT#' => self::MAX_RULES_PER_CELL,
			]),
			$code,
			['roleId' => $change->roleId, 'tableCode' => $change->tableCode, 'ruleId' => $ruleId],
		);
	}

	private function createInvalidError(?int $roleId, ?string $tableCode): UserFacingError
	{
		return new UserFacingError(
			(string)Loc::getMessage('BICONNECTOR_TABLE_CELL_RULE_ERROR_INVALID'),
			self::ERROR_RULE_INVALID,
			['roleId' => $roleId, 'tableCode' => $tableCode, 'ruleId' => null],
		);
	}
}
