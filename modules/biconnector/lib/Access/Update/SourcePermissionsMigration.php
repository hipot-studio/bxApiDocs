<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Access\Update;

use Bitrix\BIConnector\Access\Permission\PermissionDictionary;
use Bitrix\BIConnector\Access\Permission\PermissionTable;
use Bitrix\BIConnector\Access\Role\RoleUtil;
use Bitrix\BIConnector\Access\Service\SourceAccessService;
use Bitrix\BIConnector\Access\Source\SourceAccessLevel;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalSourceTable;
use Bitrix\BIConnector\Superset\Logger\Logger;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

/**
 * Carries the right of the analyst workspace over to the source axis, so that switching the axis on
 * changes nothing for anybody.
 *
 * A role holding the old right gets the right to add external data and the management of every source
 * of the axis. Other roles get nothing: no row means no access.
 *
 * Runs regardless of the flag, so the rights are ready by the time the axis is switched on. While the
 * axis is off nobody can edit its cells, so the agent keeps them in step with the old right: the sources
 * created and the roles granted the old right later are carried over, and a role that lost the old right
 * loses the sources. The run that finds the axis on is the last one: it is marked done by an option,
 * after which a value a person changed is never touched again. The axis asks for that last run itself
 * on its first use, see SourceAccessService::isEnabled(), so it never waits for the agent.
 *
 * A source created while the axis is off after the last run is remembered and carried over on the next
 * use of the axis, see grantPendingSources().
 */
final class SourcePermissionsMigration
{
	public const AGENT_NAME = 'Bitrix\\BIConnector\\Access\\Update\\SourcePermissionsMigration::runAgent();';

	private const DONE_OPTION = '~source_permissions_migrated';
	private const ADD_RIGHT_ROLES_OPTION = '~source_permissions_add_right_roles';
	/**
	 * A remembered source is an option of its own: adding one writes a single row and reads nothing,
	 * so parallel additions never overwrite each other and need no lock.
	 */
	private const PENDING_SOURCE_OPTION_PREFIX = '~source_permissions_pending_source_';
	private const LOCK_NAME = 'biconnector_source_permissions_migration';
	private const PENDING_LOCK_TIMEOUT = 10;
	private const MATRIX_LOCK_TIMEOUT = 10;

	/**
	 * How many times this hit holds the lock: the matrix holds it over its save, and the carry over
	 * of the sources started inside the save takes it once more. The database is asked only for the first one.
	 */
	private static int $lockDepth = 0;

	public static function runAgent(): string
	{
		if (!Loader::includeModule('biconnector'))
		{
			return self::AGENT_NAME;
		}

		$result = self::migrate();
		if (!$result->isSuccess())
		{
			Logger::logErrors($result->getErrors(), ['source' => 'source_permissions_migration']);
		}

		return self::isDone() ? '' : self::AGENT_NAME;
	}

	public static function isDone(): bool
	{
		return Option::get('biconnector', self::DONE_OPTION, 'N') === 'Y';
	}

	private static function isDoneInStorage(): bool
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$value = $connection->queryScalar(
			'SELECT VALUE FROM b_option'
			. " WHERE MODULE_ID = '" . $helper->forSql('biconnector') . "'"
			. " AND NAME = '" . $helper->forSql(self::DONE_OPTION) . "'"
		);

		return $value === 'Y';
	}

	public static function migrate(): Result
	{
		$result = new Result();
		if (self::isDone())
		{
			return $result;
		}

		// the last run starts from a web hit as well, so parallel hits must not grant the same cells twice
		if (!self::lock())
		{
			return $result;
		}

		try
		{
			// another hit may have finished the migration after this one read the options: a run after the
			// last one would take away the cells people changed since
			if (self::isDoneInStorage())
			{
				return $result;
			}

			$isFinal = Feature::isSourcePermissionsEnabled();
			$sourceIds = self::getAxisSourceIds();
			$legacyRoleIds = self::getLegacyRoleIds();
			self::revokeFromOtherRoles($legacyRoleIds);
			self::revokeAddRightFromOtherRoles($legacyRoleIds);
			self::grantRoles($legacyRoleIds, $sourceIds);
			// only the sources read above are carried over: one remembered after the read stays remembered
			self::forgetPendingSources(array_intersect(self::readPendingSourceIdsFromStorage(), $sourceIds));

			if ($isFinal)
			{
				Option::set('biconnector', self::DONE_OPTION, 'Y');
			}
		}
		catch (\Throwable $exception)
		{
			return $result->addError(new Error($exception->getMessage(), 'BICONNECTOR_SOURCE_MIGRATION_FAILED'));
		}
		finally
		{
			self::unlock();
		}

		PermissionDictionary::clearGroupPermissions();
		SourceAccessService::resetCache();

		return $result;
	}

	/**
	 * Remembers a source of the axis created while the axis is off. Before the last run there is nothing to
	 * remember: every run carries over all the sources. After it the cells are never rebuilt, so the source
	 * waits here for the axis to be switched on again, see grantPendingSources().
	 *
	 * The lock tells which of the two cases it is. When the lock is not given in time the source is
	 * remembered anyway rather than lost: a source the running migration carries over is forgotten by it,
	 * and a source that has cells by the time it is carried over is skipped.
	 *
	 * @param int $sourceId
	 *
	 * @return Result
	 */
	public static function rememberSourceCreatedWhileOff(int $sourceId): Result
	{
		$result = new Result();
		if ($sourceId <= 0)
		{
			return $result;
		}

		$isLocked = self::lock(self::PENDING_LOCK_TIMEOUT);

		try
		{
			if (!$isLocked || self::isDoneInStorage())
			{
				Option::set('biconnector', self::PENDING_SOURCE_OPTION_PREFIX . $sourceId, 'Y');
			}
		}
		catch (\Throwable $exception)
		{
			return $result->addError(new Error($exception->getMessage(), 'BICONNECTOR_SOURCE_MIGRATION_FAILED'));
		}
		finally
		{
			if ($isLocked)
			{
				self::unlock();
			}
		}

		return $result;
	}

	public static function hasPendingSources(): bool
	{
		foreach (array_keys(Option::getForModule('biconnector')) as $name)
		{
			if (str_starts_with((string)$name, self::PENDING_SOURCE_OPTION_PREFIX))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Carries over the sources created while the axis was off: a remembered source nobody has a cell of is
	 * given to the roles holding the right of the analyst workspace, as the first run did. The cells stored
	 * since are neither rebuilt nor taken away, and the other sources are not touched: a source whose cells
	 * were all taken away by a person stays closed.
	 *
	 * @return Result
	 */
	public static function grantPendingSources(): Result
	{
		$result = new Result();
		if (!self::hasPendingSources())
		{
			return $result;
		}

		// another hit holding the lock carries the sources over, adds one more to carry over later or saves
		// the cells of the matrix: the sources wait for a later hit
		if (!self::lock())
		{
			return $result;
		}

		try
		{
			$pendingSourceIds = self::readPendingSourceIdsFromStorage();
			$sourceIds = array_intersect($pendingSourceIds, self::getAxisSourceIds());
			$sourceIds = array_values(array_diff($sourceIds, self::getSourceIdsWithCells($sourceIds)));
			$legacyRoleIds = self::getLegacyRoleIds();

			$insert = [];
			foreach (array_keys($legacyRoleIds) as $roleId)
			{
				foreach ($sourceIds as $sourceId)
				{
					$insert[] = [
						'ROLE_ID' => $roleId,
						'PERMISSION_ID' => PermissionDictionary::getSourcePermissionId($sourceId),
						'VALUE' => SourceAccessLevel::Manage->value,
					];
				}
			}
			RoleUtil::insertPermissions($insert);
			// a source remembered after the read stays remembered for the next run
			self::forgetPendingSources($pendingSourceIds);
		}
		catch (\Throwable $exception)
		{
			return $result->addError(new Error($exception->getMessage(), 'BICONNECTOR_SOURCE_MIGRATION_FAILED'));
		}
		finally
		{
			self::unlock();
		}

		PermissionDictionary::clearGroupPermissions();
		SourceAccessService::resetCache();

		return $result;
	}

	/**
	 * Takes the lock of the migration over a save of the source cells of the matrix and until its
	 * transaction is committed. Otherwise the carry over could find no cell of a source just before the
	 * save writes one, and give the management over the restriction a person has just saved.
	 *
	 * @return bool False when the migration or the carry over holds the lock longer than the save waits.
	 */
	public static function lockForMatrixSave(): bool
	{
		return self::lock(self::MATRIX_LOCK_TIMEOUT);
	}

	public static function unlockAfterMatrixSave(): void
	{
		self::unlock();
	}

	private static function lock(int $timeout = 0): bool
	{
		if (self::$lockDepth === 0 && !Application::getConnection()->lock(self::LOCK_NAME, $timeout))
		{
			return false;
		}

		self::$lockDepth++;

		return true;
	}

	private static function unlock(): void
	{
		if (self::$lockDepth === 0)
		{
			return;
		}

		self::$lockDepth--;
		if (self::$lockDepth === 0)
		{
			Application::getConnection()->unlock(self::LOCK_NAME);
		}
	}

	/**
	 * @return int[]
	 */
	private static function readPendingSourceIdsFromStorage(): array
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		// the underscore of the prefix matches any character in LIKE, so the names are checked once more below
		$rows = $connection->query(
			'SELECT NAME FROM b_option'
			. " WHERE MODULE_ID = '" . $helper->forSql('biconnector') . "'"
			. " AND NAME LIKE '" . $helper->forSql(self::PENDING_SOURCE_OPTION_PREFIX) . "%'"
		);
		$sourceIds = [];
		while ($row = $rows->fetch())
		{
			$name = (string)$row['NAME'];
			$sourceId = (int)substr($name, strlen(self::PENDING_SOURCE_OPTION_PREFIX));
			if (str_starts_with($name, self::PENDING_SOURCE_OPTION_PREFIX) && $sourceId > 0)
			{
				$sourceIds[] = $sourceId;
			}
		}

		return $sourceIds;
	}

	/**
	 * @param int[] $sourceIds
	 *
	 * @return void
	 */
	private static function forgetPendingSources(array $sourceIds): void
	{
		foreach (array_unique(array_map('intval', $sourceIds)) as $sourceId)
		{
			Option::delete('biconnector', ['name' => self::PENDING_SOURCE_OPTION_PREFIX . $sourceId]);
		}
	}

	/**
	 * @param int[] $sourceIds
	 *
	 * @return int[] Ids of the given sources any role has a cell of.
	 */
	private static function getSourceIdsWithCells(array $sourceIds): array
	{
		if (empty($sourceIds))
		{
			return [];
		}

		$rows = PermissionTable::getList([
			'select' => ['PERMISSION_ID'],
			'filter' => ['@PERMISSION_ID' => array_map(PermissionDictionary::getSourcePermissionId(...), $sourceIds)],
			'group' => ['PERMISSION_ID'],
		]);
		$result = [];
		while ($row = $rows->fetch())
		{
			$sourceId = PermissionDictionary::getSourceIdFromPermission((string)$row['PERMISSION_ID']);
			if ($sourceId !== null)
			{
				$result[] = $sourceId;
			}
		}

		return $result;
	}

	/**
	 * @return int[] Ids of the sources of the axis.
	 */
	private static function getAxisSourceIds(): array
	{
		$rows = ExternalSourceTable::getList([
			'select' => ['ID'],
			'filter' => ['!@TYPE' => PermissionDictionary::getSourceTypesOutsideAxis()],
		])->fetchAll();

		return array_map('intval', array_column($rows, 'ID'));
	}

	/**
	 * @return array<int, true> Roles holding the right of the analyst workspace, by the role id.
	 */
	private static function getLegacyRoleIds(): array
	{
		$legacyRoleIds = [];
		$rows = PermissionTable::getList([
			'select' => ['ROLE_ID', 'VALUE'],
			'filter' => ['=PERMISSION_ID' => (string)PermissionDictionary::BIC_EXTERNAL_DASHBOARD_CONFIG],
		]);
		while ($row = $rows->fetch())
		{
			if ((int)$row['VALUE'] === PermissionDictionary::VALUE_YES)
			{
				$legacyRoleIds[(int)$row['ROLE_ID']] = true;
			}
		}

		return $legacyRoleIds;
	}

	/**
	 * Takes the sources from the roles that no longer hold the old right. The cells are not editable
	 * before the last run - the axis runs it on its first use - so every stored one was written here.
	 *
	 * @param array<int, true> $legacyRoleIds
	 *
	 * @return void
	 */
	private static function revokeFromOtherRoles(array $legacyRoleIds): void
	{
		$filter = ['%=PERMISSION_ID' => 'S%'];
		if (!empty($legacyRoleIds))
		{
			$filter['!@ROLE_ID'] = array_keys($legacyRoleIds);
		}

		$staleIds = [];
		$rows = PermissionTable::getList(['select' => ['ID', 'PERMISSION_ID'], 'filter' => $filter]);
		while ($row = $rows->fetch())
		{
			if (PermissionDictionary::isSourcePermission((string)$row['PERMISSION_ID']))
			{
				$staleIds[] = (int)$row['ID'];
			}
		}

		if (!empty($staleIds))
		{
			PermissionTable::deleteList(['@ID' => $staleIds]);
		}
	}

	/**
	 * @param array<int, true> $legacyRoleIds
	 * @param int[] $sourceIds
	 *
	 * @return void
	 */
	private static function grantRoles(array $legacyRoleIds, array $sourceIds): void
	{
		if (empty($legacyRoleIds))
		{
			return;
		}

		$permissionIds = [(string)PermissionDictionary::BIC_EXTERNAL_DATA_ADD];
		foreach ($sourceIds as $sourceId)
		{
			$permissionIds[] = PermissionDictionary::getSourcePermissionId((int)$sourceId);
		}

		$existing = [];
		$rows = PermissionTable::getList([
			'select' => ['ROLE_ID', 'PERMISSION_ID'],
			'filter' => [
				'@ROLE_ID' => array_keys($legacyRoleIds),
				'@PERMISSION_ID' => $permissionIds,
			],
		]);
		while ($row = $rows->fetch())
		{
			$existing[(int)$row['ROLE_ID']][(string)$row['PERMISSION_ID']] = true;
		}

		$insert = [];
		$grantedAddRoleIds = [];
		foreach (array_keys($legacyRoleIds) as $roleId)
		{
			foreach ($permissionIds as $permissionId)
			{
				if (isset($existing[$roleId][$permissionId]))
				{
					continue;
				}

				$insert[] = [
					'ROLE_ID' => $roleId,
					'PERMISSION_ID' => $permissionId,
					'VALUE' => PermissionDictionary::isSourcePermission($permissionId)
						? SourceAccessLevel::Manage->value
						: PermissionDictionary::VALUE_YES,
				];
				if (!PermissionDictionary::isSourcePermission($permissionId))
				{
					$grantedAddRoleIds[] = $roleId;
				}
			}
		}

		RoleUtil::insertPermissions($insert);
		if (!empty($grantedAddRoleIds))
		{
			self::setAddRightRoleIds(array_merge(self::getAddRightRoleIds(), $grantedAddRoleIds));
		}
	}

	/**
	 * Takes the right to add external data from the roles that no longer hold the old right, but only
	 * where this migration gave it: the preinstalled roles get it with no old right at all.
	 *
	 * @param array<int, true> $legacyRoleIds
	 *
	 * @return void
	 */
	private static function revokeAddRightFromOtherRoles(array $legacyRoleIds): void
	{
		$grantedRoleIds = self::getAddRightRoleIds();
		$staleRoleIds = array_values(array_filter(
			$grantedRoleIds,
			static fn(int $roleId): bool => !isset($legacyRoleIds[$roleId]),
		));
		if (empty($staleRoleIds))
		{
			return;
		}

		PermissionTable::deleteList([
			'@ROLE_ID' => $staleRoleIds,
			'=PERMISSION_ID' => (string)PermissionDictionary::BIC_EXTERNAL_DATA_ADD,
		]);
		self::setAddRightRoleIds(array_diff($grantedRoleIds, $staleRoleIds));
	}

	/**
	 * @return int[]
	 */
	private static function getAddRightRoleIds(): array
	{
		$roleIds = json_decode(Option::get('biconnector', self::ADD_RIGHT_ROLES_OPTION, '[]'), true);

		return is_array($roleIds) ? array_map('intval', $roleIds) : [];
	}

	/**
	 * @param int[] $roleIds
	 *
	 * @return void
	 */
	private static function setAddRightRoleIds(array $roleIds): void
	{
		$roleIds = array_values(array_unique(array_map('intval', $roleIds)));
		Option::set('biconnector', self::ADD_RIGHT_ROLES_OPTION, json_encode($roleIds));
	}
}
