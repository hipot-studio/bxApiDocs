<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Access\Service;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Model\UserAccessItem;
use Bitrix\BIConnector\Access\Permission\PermissionDictionary;
use Bitrix\BIConnector\Access\Permission\PermissionTable;
use Bitrix\BIConnector\Access\Role\RoleDictionary;
use Bitrix\BIConnector\Access\Role\RoleTable;
use Bitrix\BIConnector\Access\Role\RoleUtil;
use Bitrix\BIConnector\Access\Source\SourceAccessLevel;
use Bitrix\BIConnector\Access\Update\SourcePermissionsMigration;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Superset\Logger\Logger;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalSourceTable;
use Bitrix\Main\Engine\CurrentUser;

/**
 * Computes the level of access of a person to the external sources.
 *
 * One instance per hit: the sources and the computed levels are memoized, so a list of a
 * hundred sources costs a fixed number of queries. The rights of the roles come from UserAccessItem,
 * which memoizes them on its own.
 *
 * Order of the computation with the axis on: an administrator or the holder of the right to configure
 * source access manages everything; otherwise the maximum over the roles of the person. With the axis off the previous behaviour
 * stands: the right of the analyst workspace manages every source, and nothing else gives access.
 */
final class SourceAccessService
{
	private static ?self $instance = null;

	private bool $isMigrationAttempted = false;

	/** @var array<int, array{TYPE: string, CREATED_BY_ID: int}>|null Every source, by its id. */
	private ?array $sources = null;


	/** @var array<int, array<int, SourceAccessLevel>> Levels, by the user id and the source id. */
	private array $levels = [];

	public static function getInstance(): self
	{
		self::$instance ??= new self();

		return self::$instance;
	}

	/**
	 * Drops the memoized state, after a write of the rights or of the sources within the same hit.
	 *
	 * @return void
	 */
	public static function resetCache(): void
	{
		self::$instance = null;
	}

	/**
	 * On the first use after the switch the migration carries over what appeared since its last run,
	 * so nobody loses a source the old right gave them: the sources of the last run, and after it the
	 * sources created while the axis was off.
	 *
	 * @return bool
	 */
	public function isEnabled(): bool
	{
		if (!Feature::isSourcePermissionsEnabled())
		{
			return false;
		}

		// a failed run is not repeated for every computed level: a later hit or the agent repeats it
		if (!$this->isMigrationAttempted)
		{
			$this->isMigrationAttempted = true;
			$migrationResult =
				SourcePermissionsMigration::isDone()
					? SourcePermissionsMigration::grantPendingSources()
					: SourcePermissionsMigration::migrate()
			;
			if (!$migrationResult->isSuccess())
			{
				Logger::logErrors($migrationResult->getErrors(), ['source' => 'source_permissions_migration']);
			}
		}

		return true;
	}

	public function getLevel(int $sourceId, ?int $userId = null): SourceAccessLevel
	{
		$userId = $this->resolveUserId($userId);
		if ($sourceId <= 0 || $userId <= 0)
		{
			return SourceAccessLevel::None;
		}

		if (!isset($this->levels[$userId][$sourceId]))
		{
			$this->levels[$userId][$sourceId] = $this->computeLevel($sourceId, $userId);
		}

		return $this->levels[$userId][$sourceId];
	}

	public function canUse(int $sourceId, ?int $userId = null): bool
	{
		return $this->getLevel($sourceId, $userId)->isAtLeast(SourceAccessLevel::Use);
	}

	public function canManage(int $sourceId, ?int $userId = null): bool
	{
		return $this->getLevel($sourceId, $userId) === SourceAccessLevel::Manage;
	}

	/**
	 * Whether the person may work with a saved table of the source.
	 *
	 * A saved table follows the rights of the tables. Without the table axis those rights let in everybody who
	 * enters the workspace, and the source axis lets in the people who only use some connection. So without
	 * the table axis a saved table stays with the holders of the workspace right and the people who use its
	 * connection; a table of a source outside the axis follows the right to add external data.
	 *
	 * @param int $sourceId Source of the table, 0 for a table without one.
	 * @param int|null $userId
	 *
	 * @return bool
	 */
	public function canWorkWithStoredTable(int $sourceId, ?int $userId = null): bool
	{
		if (!$this->limitsStoredTables($userId))
		{
			return true;
		}

		if ($sourceId > 0 && $this->isAxisSource($sourceId))
		{
			return $this->canUse($sourceId, $userId);
		}

		return $this->canAddExternalData($userId);
	}

	/**
	 * Whether canWorkWithStoredTable() may refuse the person anything: a list asks it before reading the sources
	 * of its tables.
	 *
	 * @param int|null $userId
	 *
	 * @return bool
	 */
	public function limitsStoredTables(?int $userId = null): bool
	{
		if (!$this->isEnabled() || Feature::isTablePermissionsEnabled())
		{
			return false;
		}

		$userId = $this->resolveUserId($userId);
		if ($userId <= 0)
		{
			return true;
		}

		$user = $this->getUser($userId);

		return
			!$user->isAdmin()
			&& !$user->getPermission((string)PermissionDictionary::BIC_EXTERNAL_DASHBOARD_CONFIG)
		;
	}

	/**
	 * @param int[] $sourceIds
	 * @param int|null $userId
	 *
	 * @return int[] The ids the person can at least use, in the order given.
	 */
	public function filterUsable(array $sourceIds, ?int $userId = null): array
	{
		$result = [];
		foreach ($sourceIds as $sourceId)
		{
			$sourceId = (int)$sourceId;
			if ($this->canUse($sourceId, $userId))
			{
				$result[] = $sourceId;
			}
		}

		return array_values(array_unique($result));
	}

	/**
	 * @param int|null $userId
	 *
	 * @return int[] Ids of the sources of the axis the person manages.
	 */
	public function getManageableSourceIds(?int $userId = null): array
	{
		$result = [];
		foreach ($this->getAxisSourceIds() as $sourceId)
		{
			if ($this->canManage($sourceId, $userId))
			{
				$result[] = $sourceId;
			}
		}

		return $result;
	}

	/**
	 * The person opens the rights matrix for the sources alone: to set access to all of them, or to the ones
	 * the person manages.
	 *
	 * @param int|null $userId
	 *
	 * @return bool
	 */
	public function canOpenSourceRights(?int $userId = null): bool
	{
		if (!$this->isEnabled())
		{
			return false;
		}

		if ($this->canEditSourceRights($userId))
		{
			return true;
		}

		// asked on every page of the workspace, so the first managed source is enough
		foreach ($this->getAxisSourceIds() as $sourceId)
		{
			if ($this->canManage($sourceId, $userId))
			{
				return true;
			}
		}

		return false;
	}

	public function canAddExternalData(?int $userId = null): bool
	{
		$userId = $this->resolveUserId($userId);
		if ($userId <= 0)
		{
			return false;
		}

		if (!$this->isEnabled())
		{
			return $this->hasLegacyAccess($userId);
		}

		$user = $this->getUser($userId);

		return $user->isAdmin() || (bool)$user->getPermission((string)PermissionDictionary::BIC_EXTERNAL_DATA_ADD);
	}

	public function canEditSourceRights(?int $userId = null): bool
	{
		$userId = $this->resolveUserId($userId);
		if ($userId <= 0)
		{
			return false;
		}

		$user = $this->getUser($userId);

		return
			$user->isAdmin()
			|| (bool)$user->getPermission((string)PermissionDictionary::BIC_SETTINGS_EDIT_SOURCE_RIGHTS)
			|| (bool)$user->getPermission((string)PermissionDictionary::BIC_SETTINGS_EDIT_RIGHTS)
		;
	}

	/**
	 * The roles of the person that give the right to add external data: a source the person creates is
	 * managed by these roles (AC-015, AC-032, AC-033).
	 *
	 * @param int|null $userId
	 *
	 * @return array<int, string> Names of the roles, by the role id.
	 */
	public function getCreatorRoles(?int $userId = null): array
	{
		$roleIds = $this->getUserRoleIds($userId);
		if (empty($roleIds))
		{
			return [];
		}

		$grantingRoleIds = array_map('intval', array_column(
			PermissionTable::getList([
				'select' => ['ROLE_ID'],
				'filter' => [
					'@ROLE_ID' => $roleIds,
					'=PERMISSION_ID' => (string)PermissionDictionary::BIC_EXTERNAL_DATA_ADD,
					'=VALUE' => PermissionDictionary::VALUE_YES,
				],
			])->fetchAll(),
			'ROLE_ID',
		));
		if (empty($grantingRoleIds))
		{
			return [];
		}

		$roles = [];
		$rows = RoleTable::getList([
			'select' => ['ID', 'NAME'],
			'filter' => ['@ID' => array_values(array_unique($grantingRoleIds))],
			'order' => ['ID' => 'ASC'],
		]);
		while ($row = $rows->fetch())
		{
			$roles[(int)$row['ID']] = (string)(RoleDictionary::getRoleName($row['NAME']) ?? $row['NAME']);
		}

		return $roles;
	}

	/**
	 * Gives the management of a new source to the roles of its creator that give the right to add external
	 * data. The cells are ordinary cells of the matrix: they are changed and taken away as any other.
	 * With the axis off no cell is written: the migration carries the source over when the axis is switched on.
	 *
	 * @param int $sourceId
	 * @param int $userId
	 *
	 * @return array<int, string> Names of the roles that got the management, by the role id.
	 */
	public function grantCreatorRoles(int $sourceId, int $userId): array
	{
		if ($sourceId <= 0)
		{
			return [];
		}

		$this->sources = null;
		if (!$this->isAxisSource($sourceId))
		{
			return [];
		}

		if (!$this->isEnabled())
		{
			$rememberResult = SourcePermissionsMigration::rememberSourceCreatedWhileOff($sourceId);
			if (!$rememberResult->isSuccess())
			{
				Logger::logErrors($rememberResult->getErrors(), ['source' => 'source_permissions_migration']);
			}

			return [];
		}

		if ($userId <= 0)
		{
			return [];
		}

		$roles = $this->getCreatorRoles($userId);
		if (empty($roles))
		{
			return [];
		}

		$permissionId = PermissionDictionary::getSourcePermissionId($sourceId);
		$existing = array_map('intval', array_column(
			PermissionTable::getList([
				'select' => ['ROLE_ID'],
				'filter' => ['@ROLE_ID' => array_keys($roles), '=PERMISSION_ID' => $permissionId],
			])->fetchAll(),
			'ROLE_ID',
		));

		$insert = [];
		foreach (array_keys($roles) as $roleId)
		{
			if (!in_array($roleId, $existing, true))
			{
				$insert[] = [
					'ROLE_ID' => $roleId,
					'PERMISSION_ID' => $permissionId,
					'VALUE' => SourceAccessLevel::Manage->value,
				];
			}
		}
		RoleUtil::insertPermissions($insert);
		PermissionDictionary::clearGroupPermissions();
		self::resetCache();

		return $roles;
	}

	/**
	 * Forgets the cells of the roles of a deleted source.
	 *
	 * @param int $sourceId
	 *
	 * @return void
	 */
	public function deleteSourceAccess(int $sourceId): void
	{
		if ($sourceId <= 0)
		{
			return;
		}

		PermissionTable::deleteList(['=PERMISSION_ID' => PermissionDictionary::getSourcePermissionId($sourceId)]);
		PermissionDictionary::clearGroupPermissions();
		self::resetCache();
	}

	/**
	 * @return int[] Ids of the sources the axis covers.
	 */
	public function getAxisSourceIds(): array
	{
		return array_values(array_filter(
			array_keys($this->getSources()),
			fn(int $sourceId): bool => $this->isAxisSource($sourceId),
		));
	}

	public function sourceExists(int $sourceId): bool
	{
		return isset($this->getSources()[$sourceId]);
	}

	public function isAxisSource(int $sourceId): bool
	{
		$source = $this->getSources()[$sourceId] ?? null;

		return
			$source !== null
			&& !in_array($source['TYPE'], PermissionDictionary::getSourceTypesOutsideAxis(), true)
		;
	}

	private function computeLevel(int $sourceId, int $userId): SourceAccessLevel
	{
		if (!isset($this->getSources()[$sourceId]))
		{
			return SourceAccessLevel::None;
		}

		if (!$this->isEnabled())
		{
			return $this->hasLegacyAccess($userId) ? SourceAccessLevel::Manage : SourceAccessLevel::None;
		}

		// the sources outside the axis have no row in the matrix and follow the right to add external data
		if (!$this->isAxisSource($sourceId))
		{
			return $this->canAddExternalData($userId) ? SourceAccessLevel::Manage : SourceAccessLevel::None;
		}

		if ($this->canEditSourceRights($userId))
		{
			return SourceAccessLevel::Manage;
		}

		// the cell is a dependent one, so the rows of the roles come as a list: the highest level wins (AC-011)
		$permissionId = PermissionDictionary::getSourcePermissionId($sourceId);
		$values = $this->getUser($userId)->getPermissionMulti($permissionId) ?? [];
		$level = SourceAccessLevel::None;
		foreach ($values as $value)
		{
			$candidate = SourceAccessLevel::fromStoredValue($value);
			if ($candidate->isAtLeast($level))
			{
				$level = $candidate;
			}
		}

		return $level;
	}

	private function hasLegacyAccess(int $userId): bool
	{
		return AccessController::getInstance($userId)->check(ActionDictionary::ACTION_BIC_EXTERNAL_DASHBOARD_CONFIG);
	}

	private function resolveUserId(?int $userId): int
	{
		return $userId ?? (int)CurrentUser::get()->getId();
	}

	public function isAdmin(?int $userId = null): bool
	{
		$userId = $this->resolveUserId($userId);

		return $userId > 0 && $this->getUser($userId)->isAdmin();
	}

	/**
	 * @param int|null $userId
	 *
	 * @return int[] Ids of the roles the person is a member of.
	 */
	public function getUserRoleIds(?int $userId = null): array
	{
		$userId = $this->resolveUserId($userId);

		return $userId > 0 ? array_map('intval', $this->getUser($userId)->getRoles()) : [];
	}

	private function getUser(int $userId): UserAccessItem
	{
		/** @var UserAccessItem $user */
		$user = UserAccessItem::createFromId($userId);

		return $user;
	}

	/**
	 * @return array<int, array{TYPE: string, CREATED_BY_ID: int}>
	 */
	private function getSources(): array
	{
		if ($this->sources !== null)
		{
			return $this->sources;
		}

		$this->sources = [];
		$rows = ExternalSourceTable::getList([
			'select' => ['ID', 'TYPE', 'CREATED_BY_ID'],
		]);
		while ($row = $rows->fetch())
		{
			$this->sources[(int)$row['ID']] = [
				'TYPE' => (string)$row['TYPE'],
				'CREATED_BY_ID' => (int)$row['CREATED_BY_ID'],
			];
		}

		return $this->sources;
	}
}
