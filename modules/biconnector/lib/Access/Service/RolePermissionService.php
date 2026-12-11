<?php

namespace Bitrix\BIConnector\Access\Service;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\Component\PermissionSection\DashboardGroupSection;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Permission\PermissionDictionary;
use Bitrix\BIConnector\Access\Permission\PermissionTable;
use Bitrix\BIConnector\Access\Role\RoleDictionary;
use Bitrix\BIConnector\Access\Role\RoleTable;
use Bitrix\BIConnector\Access\Role\RoleUtil;
use Bitrix\BIConnector\Access\Source\SourceAccessLevel;
use Bitrix\BIConnector\Access\TableGroup\TableGroupBindingTable;
use Bitrix\BIConnector\Access\TableGroup\TableGroupTable;
use Bitrix\BIConnector\Access\Table\PermissionCacheResetNotifier;
use Bitrix\BIConnector\Access\Update\SourcePermissionsMigration;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalSourceTable;
use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkChangeService;
use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkError;
use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkErrorPresenter;
use Bitrix\BIConnector\Internal\Services\TableCell\CellRuleService;
use Bitrix\BIConnector\Internal\Services\TableCell\RoleLocker;
use Bitrix\BIConnector\Internal\Services\TableCell\TableCellService;
use Bitrix\BIConnector\Public\Command\TableCell\SaveCellRulesCommand;
use Bitrix\BIConnector\Public\Command\TableCell\SaveTableCellsCommand;
use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\BIConnector\Superset\MarketDashboardManager;
use Bitrix\Main\Application;
use Bitrix\Main\Security\Random;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Text\Encoding;

final class RolePermissionService
{
	private const SNAPSHOT_SESSION_KEY = 'BICONNECTOR_SOURCE_RIGHTS_SNAPSHOT';
	private const SNAPSHOT_SESSION_LIMIT = 20;
	private const MANAGE_LOSS_SESSION_KEY = 'BICONNECTOR_SOURCE_MANAGE_LOSS_CONFIRMED';
	public const ERROR_SOURCE_MANAGE_LOSS = 'BICONNECTOR_SOURCE_MANAGE_LOSS';
	public const ERROR_SOURCE_RIGHTS_LOCKED = 'BICONNECTOR_SOURCE_RIGHTS_LOCKED';

	private const DB_ERROR_KEY = 'BICONNECTOR_CONFIG_PERMISSIONS_DB_ERROR';

	/**
	 * Id the matrix gives a table group it has drawn but nobody has created yet.
	 */
	private const TABLE_GROUP_PLACEHOLDER_PREFIX = 'new_T';

	/**
	 * Attempts the search of a free number for a default name is given.
	 */
	private const DEFAULT_NAME_ATTEMPTS = 10;

	/**
	 * Name of a group nobody named on a portal the phrase of the default name never reached.
	 */
	private const DEFAULT_NAME_FALLBACK = 'New group';

	private RoleRelationService $roleRelationService;

	/** @var \Closure(): bool */
	private \Closure $isDashboardExportEnabled;

	private ?TableLinkChangeService $tableLinkChangeService;

	/**
	 * @param (\Closure(): bool)|null $isDashboardExportEnabled Whether the matrix shows the export of reports.
	 * @param TableLinkChangeService|null $tableLinkChangeService Applies the changes of the links between table
	 *        rows the groups of the matrix carry.
	 */
	public function __construct(
		?\Closure $isDashboardExportEnabled = null,
		?TableLinkChangeService $tableLinkChangeService = null,
	)
	{
		$this->roleRelationService = new RoleRelationService();
		$this->isDashboardExportEnabled = $isDashboardExportEnabled
			?? static fn(): bool => MarketDashboardManager::getInstance()->isExportEnabled()
		;
		$this->tableLinkChangeService = $tableLinkChangeService;
	}

	/**
	 * Saves the matrix, see saveWithinTransaction().
	 *
	 * A save that carries source cells holds the lock of the source migration until its transaction is
	 * committed: the carry over of the sources created while the axis was off reads the stored cells and
	 * must not give the management of a source over the cells this save is writing.
	 *
	 * @param array $permissionSettings
	 * @param array $accessRights
	 * @param int[] $deletedTableGroupIds
	 * @param bool $isRolesKept
	 * @param array<string, int>|null $sourceOriginals
	 * @param bool $isManageLossConfirmed
	 *
	 * @return Result
	 */
	public function saveRolePermissions(
		array $permissionSettings,
		array $accessRights = [],
		array $deletedTableGroupIds = [],
		bool $isRolesKept = false,
		?array $sourceOriginals = null,
		bool $isManageLossConfirmed = true,
	): Result
	{
		$isLocked = false;
		if (self::hasSourceAxisCells($permissionSettings) && SourceAccessService::getInstance()->isEnabled())
		{
			if (!SourcePermissionsMigration::lockForMatrixSave())
			{
				return (new Result())->addError(new UserFacingError(
					(string)Loc::getMessage('BICONNECTOR_ACCESS_SOURCE_RIGHTS_LOCKED'),
					self::ERROR_SOURCE_RIGHTS_LOCKED,
				));
			}

			$isLocked = true;
		}

		try
		{
			return $this->saveWithinTransaction(
				$permissionSettings,
				$accessRights,
				$deletedTableGroupIds,
				$isRolesKept,
				$sourceOriginals,
				$isManageLossConfirmed,
			);
		}
		finally
		{
			if ($isLocked)
			{
				SourcePermissionsMigration::unlockAfterMatrixSave();
			}
		}
	}

	/**
	 * Saves the matrix: the groups it mentions, the rights of the roles and the groups it dropped.
	 *
	 * The groups the person removed are deleted here rather than by the caller before the call, and
	 * the order inside the transaction is what makes the ordinary case work: the composition of the
	 * groups is written first, so a table moved out of a removed group is already in its new group
	 * by the time the deletion asks whether the removal would move anything. A refusal of any of
	 * these steps rolls the whole save back, the rights of the removed group included.
	 *
	 * @param array $permissionSettings Roles with their rights; the tableCells of a role are the overrides of
	 *        the table rights it has through its groups, array<string, TableRights|null> by table code.
	 * @param array $accessRights Cells of the matrix, the groups of both axes among them.
	 * @param int[] $deletedTableGroupIds Custom table groups the person removed from the matrix.
	 * @param bool $isRolesKept The roles of the payload are proven to be the stored ones (the person may
	 *        not manage roles and RoleManagementGuard has passed): their names and members are not
	 *        written again, only their rights.
	 * @param array<string, int>|null $sourceOriginals Source cells as the matrix showed them, see
	 * getSourceRightsSnapshot(); null compares the payload with the storage.
	 * @param bool $isManageLossConfirmed False refuses a save that takes from the person the management
	 * of a source, see applySourceCells().
	 *
	 * @return Result
	 */
	private function saveWithinTransaction(
		array $permissionSettings,
		array $accessRights,
		array $deletedTableGroupIds,
		bool $isRolesKept,
		?array $sourceOriginals,
		bool $isManageLossConfirmed,
	): Result
	{
		$sourceCells = [];
		$newRoleIds = [];
		$result = new Result();
		$db = Application::getConnection();

		$tableLinksResult = self::prepareTableLinkChanges($accessRights);
		if (!$tableLinksResult->isSuccess())
		{
			return $result->addErrors($tableLinksResult->getErrors());
		}

		['changes' => $tableLinkChanges, 'groups' => $tableLinkGroups] = $tableLinksResult->getData();

		try
		{
			$db->startTransaction();

			/*
			 * The rules a cell is linked to are locked first, before any right is written: a rule cannot be
			 * deleted under a link being saved, and the deletion of a rule locks the rule before the rights too.
			 * A person without the table rights section writes no link, so he locks no rule either.
			 */
			$isRowRulesOn = Feature::isRowRulesEnabled();
			$canEditTableCells = AccessController::getCurrent()->check(
				ActionDictionary::ACTION_BIC_SETTINGS_EDIT_TABLE_RIGHTS,
			);
			$roleLocker = new RoleLocker();
			$cellRuleService = new CellRuleService($roleLocker);
			if ($isRowRulesOn && $canEditTableCells)
			{
				$cellRuleService->lockRules($cellRuleService->collectRuleIds($permissionSettings));
			}

			/*
			 * The roles are locked before any of their rows is written, in ascending order of ids: a save that
			 * locked a role only on writing its cells would wait for it while holding the rights of the roles,
			 * and a save writing the role would wait for those rights. A role created by the save is locked
			 * once it has an id.
			 */
			$roleLocker->lock(array_map(
				static fn($setting): int => is_array($setting) ? (int)($setting['id'] ?? 0) : 0,
				$permissionSettings,
			));

			/*
			 * A cell and its links to row rules are written only through tableCells and tableRules with their
			 * checks, and MySQL compares the identifiers without case, so their rows leave the payload before
			 * anything reads it.
			 */
			$accessRights = self::dropTableCellRights($accessRights);
			foreach ($permissionSettings as &$setting)
			{
				if (isset($setting['accessRights']) && is_array($setting['accessRights']))
				{
					$setting['accessRights'] = self::dropTableCellRights($setting['accessRights']);
				}
			}
			unset($setting);

			$groupPermissionIdList = array_reduce($accessRights, static function ($carry, $permission) {
				if (
					PermissionDictionary::isDashboardGroupPermission($permission['id'])
					|| str_starts_with($permission['id'], DashboardGroupSection::PLACEHOLDER_PREFIX)
				)
				{
					$carry[] = $permission['additionalRightData']['group'];
				}

				return $carry;
			}, []);

			if (!empty($groupPermissionIdList))
			{
				$dashboardGroupMap = [];
				foreach ($groupPermissionIdList as $group)
				{
					$groupInfo = [
						'id' => str_starts_with($group['id'], 'new_')
							? null
							: PermissionDictionary::getDashboardGroupIdFromPermission($group['id']),
						'name' => $group['name'],
					];
					$scopeList = isset($group['scopes'])
						? array_column($group['scopes'], 'code')
						: [];
					$dashboards = $group['dashboards'] ?? [];

					$saveResult = DashboardGroupService::saveGroup(
						$groupInfo,
						$scopeList,
						$dashboards
					);
					if (!$saveResult->isSuccess())
					{
						$result->addErrors($saveResult->getErrors());
						$db->rollbackTransaction();

						return $result;
					}
					$dashboardGroupMap[$group['id']] = $saveResult->getData()['id'];
				}

				$permissionSettings = array_map(static function ($userGroup) use ($dashboardGroupMap) {
					foreach ($userGroup['accessRights'] as &$accessRight)
					{
						if (str_starts_with($accessRight['id'], 'new_G'))
						{
							$accessRight['id'] = PermissionDictionary::getDashboardGroupPermissionId(
								$dashboardGroupMap[$accessRight['id']]
							);
						}
					}

					return $userGroup;
				}, $permissionSettings);
			}

			// While the axis is off the matrix shows neither its general right nor the table groups, so
			// whatever of them is stored is neither replaced nor taken from the payload: a save of a matrix
			// that did not show them must not take them from the roles or change the groups.
			$isTableAxisHidden = !Feature::isTablePermissionsEnabled();
			if ($isTableAxisHidden)
			{
				$accessRights = self::dropTableAxisCells($accessRights);
				$deletedTableGroupIds = [];
			}

			$createGroupsResult = $this->createDeclaredTableGroups($accessRights);
			if (!$createGroupsResult->isSuccess())
			{
				$result->addErrors($createGroupsResult->getErrors());
				$db->rollbackTransaction();

				return $result;
			}

			// the placeholder passes no recognizer of the axis, so the rewriting stands before both
			// the filter and the application of the payload: after them the name and the composition
			// of the created group would be lost without a word
			$tableGroupMap = $createGroupsResult->getData()['map'];
			$permissionSettings = self::rewriteTableGroupPlaceholdersInSettings($permissionSettings, $tableGroupMap);
			$accessRights = self::rewriteTableGroupPlaceholders($accessRights, $tableGroupMap);

			$permissionSettings = self::dropUnresolvedTableGroupRights($permissionSettings);

			// the composition before the save is read before the groups are written; a created group had none
			$tablesInLinkGroups = self::buildTablesInLinkGroups($tableLinkGroups, $tableGroupMap);

			$tableGroupResult = $this->applyTableGroupChanges($accessRights);
			if (!$tableGroupResult->isSuccess())
			{
				$result->addErrors($tableGroupResult->getErrors());
				$db->rollbackTransaction();

				return $result;
			}

			// read without a fallback on purpose: a successful result of that method always names
			// the key, and a missing one has to be loud rather than quietly turn into "unchanged"
			$areTableGroupsChanged = (bool)$tableGroupResult->getData()['isChanged'];

			// the coverage is checked only on a save that claims a composition - a portal whose
			// table axis is off sends no group at all and must keep its save of the rights - and it
			// is checked here, inside the transaction, where the bindings just written are visible
			if ($tableGroupResult->getData()['isCompositionClaimed'])
			{
				$coverageResult = TableGroupService::check();
				if (!$coverageResult->isSuccess())
				{
					$result->addErrors($coverageResult->getErrors());
					$db->rollbackTransaction();

					return $result;
				}
			}

			$rolePermissions = new RolePermissionChanges();
			$tableCellChanges = [];
			$cellRuleChanges = [];
			foreach ($permissionSettings as &$setting)
			{
				$roleId = (int)($setting['id'] ?? 0);
				$roleTitle = (string)($setting['title'] ?? '');

				if (!$isRolesKept)
				{
					$saveRoleResult = $this->saveRole($roleTitle, $roleId);
					if (!$saveRoleResult->isSuccess())
					{
						$result->addErrors($saveRoleResult->getErrors());
						$db->rollbackTransaction();

						return $result;
					}
					if (!$roleId)
					{
						$newRoleIds[] = (int)$saveRoleResult->getData()['id'];
					}
					$roleId = $saveRoleResult->getData()['id'];
					$roleLocker->lock([$roleId]);
				}

				$setting['id'] = $roleId;

				if (array_key_exists('tableCells', $setting))
				{
					/*
					 * While the axis is off the matrix shows no table, so its cells are neither read nor written;
					 * a person without the table rights section may not touch them either, inheriting included.
					 */
					if (!$isTableAxisHidden && $canEditTableCells)
					{
						$collectResult = (new TableCellService())->collectFromPayload($roleId, $setting['tableCells']);
						if (!$collectResult->isSuccess())
						{
							$result->addErrors($collectResult->getErrors());
							$db->rollbackTransaction();

							return $result;
						}

						array_push($tableCellChanges, ...$collectResult->getData()['changes']);
					}

					unset($setting['tableCells']);
				}

				if (array_key_exists('tableRules', $setting))
				{
					/*
					 * While the row rules are off the matrix shows no rule, so the stored links stay as they are;
					 * the links are a part of the cell, so they need the table rights section as well.
					 */
					if ($isRowRulesOn && $canEditTableCells)
					{
						$collectResult = $cellRuleService->collectFromPayload($roleId, $setting['tableRules']);
						if (!$collectResult->isSuccess())
						{
							$result->addErrors($collectResult->getErrors());
							$db->rollbackTransaction();

							return $result;
						}

						array_push($cellRuleChanges, ...$collectResult->getData()['changes']);
					}

					unset($setting['tableRules']);
				}

				if (!isset($setting['accessRights']) || !is_array($setting['accessRights']))
				{
					continue;
				}

				if ($isTableAxisHidden)
				{
					$setting['accessRights'] = array_values(array_filter(
						$setting['accessRights'],
						static fn($permission): bool => !is_array($permission)
							|| !self::isTableAxisCell((string)($permission['id'] ?? '')),
					));
				}

				// the cells of the source axis are saved by the changed cells only, see applySourceCells()
				$accessRights = [];
				foreach ($setting['accessRights'] as $permission)
				{
					$permissionId = is_array($permission) ? (string)($permission['id'] ?? '') : '';
					if (self::isSourceAxisCell($permissionId))
					{
						$sourceCells[$roleId][$permissionId][] = $permission['value'] ?? null;

						continue;
					}

					$accessRights[] = $permission;
				}

				$rolePermissions->add($roleId, $accessRights);
			}
			unset($setting);

			foreach ($this->getHiddenDashboardExportRows($permissionSettings, $newRoleIds) as $roleId => $rights)
			{
				$rolePermissions->add($roleId, $rights);
			}

			if (!$rolePermissions->apply())
			{
				$errorMessage = Loc::getMessage('BICONNECTOR_APACHESUPERSET_CONFIG_PERMISSIONS_DB_ERROR');
				$result->addError(new UserFacingError($errorMessage));
				$db->rollbackTransaction();

				return $result;
			}

			if (!empty($tableCellChanges))
			{
				$tableCellsResult = (new SaveTableCellsCommand(
					$tableCellChanges,
					new TableCellService($roleLocker),
				))->run();
				if (!$tableCellsResult->isSuccess())
				{
					$result->addErrors($tableCellsResult->getErrors());
					$db->rollbackTransaction();

					return $result;
				}
			}

			if (!empty($cellRuleChanges))
			{
				$cellRulesResult = (new SaveCellRulesCommand($cellRuleChanges, $cellRuleService))->run();
				if (!$cellRulesResult->isSuccess())
				{
					$result->addErrors($cellRulesResult->getErrors());
					$db->rollbackTransaction();

					return $result;
				}
			}

			if (\Bitrix\Main\Loader::includeModule('intranet'))
			{
				\CIntranetUtils::clearMenuCache();
			}

			// The composition of a role is not a consequence of a changed right: the popup edits it on
			// its own, and a section whose rows the payload does not carry still sends its roles.
			if (!$isRolesKept)
			{
				$this->roleRelationService->saveRoleRelation($permissionSettings);
			}

			$sourceResult = $this->applySourceCells($sourceCells, $sourceOriginals, $isManageLossConfirmed);
			if (!$sourceResult->isSuccess())
			{
				$result->addErrors($sourceResult->getErrors());
				$db->rollbackTransaction();

				return $result;
			}

			if (!empty($deletedTableGroupIds))
			{
				// the composition of the groups is already written above, so a table that has left
				// the removed group is counted in its new group and no longer holds the deletion
				$deleteResult = TableGroupService::deleteCustomGroupListWithinTransaction($deletedTableGroupIds);
				if (!$deleteResult->isSuccess())
				{
					$result->addErrors($deleteResult->getErrors());
					$db->rollbackTransaction();

					return $result;
				}

				$areTableGroupsChanged = true;
			}

			// the last step: a change of a link is checked against the groups as saved, the created ones included
			if (!empty($tableLinkChanges))
			{
				$linkResult = ($this->tableLinkChangeService ?? new TableLinkChangeService())->apply(
					$tableLinkChanges,
					$tablesInLinkGroups,
					true,
					(int)CurrentUser::get()->getId(),
				);
				if (!$linkResult->isSuccess())
				{
					$result->addErrors($linkResult->getErrors());
					$db->rollbackTransaction();

					return $result;
				}
			}

			$db->commitTransaction();

			// the groups were written inside the transaction that has just been committed, so the
			// caches of the axis are emptied here: once for the whole save, not for every group
			if ($areTableGroupsChanged)
			{
				TableGroupService::resetGroupCaches();
			}

			$result->setData(['permissionSettings' => $permissionSettings]);

			// After the commit and never inside the transaction: the rights are saved in one, and an
			// outbound call has no business there.
			PermissionCacheResetNotifier::notifyChanged();
		}
		catch (\Throwable $e)
		{
			$db->rollbackTransaction();
			$result->addError(new Error($e->getMessage()));
		}

		return $result;
	}

	/**
	 * Checks the changes of the links between table rows the matrix carries and writes nothing: the screen asks it
	 * before it deletes the roles and the groups of dashboards apart from the save, so that a save refused for the
	 * links leaves them in place. The save checks the changes again inside its transaction, by the matrix as saved.
	 *
	 * @param array $accessRights Cells of the matrix as the save gets them.
	 *
	 * @return Result The error is the one the save would give for the links.
	 */
	public function checkTableLinkChangesBeforeSave(array $accessRights): Result
	{
		$tableLinksResult = self::prepareTableLinkChanges($accessRights);
		if (!$tableLinksResult->isSuccess())
		{
			return (new Result())->addErrors($tableLinksResult->getErrors());
		}

		['changes' => $tableLinkChanges, 'groups' => $tableLinkGroups] = $tableLinksResult->getData();
		if (empty($tableLinkChanges))
		{
			return new Result();
		}

		// no group is created yet: a group of a placeholder holds the tables of the payload, as in the save
		return ($this->tableLinkChangeService ?? new TableLinkChangeService())->check(
			$tableLinkChanges,
			self::buildTablesInLinkGroups($tableLinkGroups, []),
			true,
		);
	}

	/**
	 * Refuses a matrix whose table groups carry changes of the links between table rows while the links are off or
	 * the person may not change them. The whole save is refused: the changes are never dropped in silence.
	 *
	 * The caller asks this of the payload as it came, before the rows of the sections the person does not have are
	 * cut off: a change in such a row is refused rather than lost with it.
	 *
	 * @param array $accessRights Cells of the matrix, the groups of the table axis among them.
	 *
	 * @return Result The error is a UserFacingError of TableLinkError.
	 */
	public static function checkTableLinkChanges(array $accessRights): Result
	{
		$result = new Result();
		if (empty(self::collectTableLinkGroups($accessRights)))
		{
			return $result;
		}

		$code = null;
		if (!Feature::isTableLinksEnabled())
		{
			$code = TableLinkError::FEATURE_DISABLED;
		}
		elseif (!(new TableLinkAccess())->canEditInSlider((int)CurrentUser::get()->getId()))
		{
			$code = TableLinkError::ACCESS_DENIED;
		}

		if ($code !== null)
		{
			$result->addError((new TableLinkErrorPresenter())->present(TableLinkError::create($code)));
		}

		return $result;
	}

	/**
	 * The changes of the links the groups of the matrix carry: the table of a row comes under each of its groups,
	 * so the same change comes several times and is taken once.
	 *
	 * @param array $accessRights
	 *
	 * @return Result Data: ['changes' => array of TableLinkChangeService::normalize(), 'groups' =>
	 *     list<array{permissionId: string, tableCodes: string[], changedTableCodes: string[]}>].
	 */
	private static function prepareTableLinkChanges(array $accessRights): Result
	{
		$result = new Result();

		$groups = self::collectTableLinkGroups($accessRights);
		if (empty($groups))
		{
			return $result->setData(['changes' => [], 'groups' => []]);
		}

		// not only the screen saves the matrix
		$accessResult = self::checkTableLinkChanges($accessRights);
		if (!$accessResult->isSuccess())
		{
			return $result->addErrors($accessResult->getErrors());
		}

		$changes = [];
		$preparedGroups = [];
		foreach ($groups as $group)
		{
			$normalized = TableLinkChangeService::normalize($group['tableLinks']);
			if (!$normalized->isSuccess())
			{
				return $result->addErrors($normalized->getErrors());
			}

			$groupChanges = $normalized->getData()['changes'];
			foreach ($groupChanges as $change)
			{
				$changes[serialize($change)] = $change;
			}

			$preparedGroups[] = [
				'permissionId' => $group['permissionId'],
				'tableCodes' => $group['tableCodes'],
				'changedTableCodes' => array_column($groupChanges, 'tableCode'),
			];
		}

		// different changes of one table from different groups are refused here
		$merged = TableLinkChangeService::normalize(array_values($changes));
		if (!$merged->isSuccess())
		{
			return $result->addErrors($merged->getErrors());
		}

		return $result->setData(['changes' => $merged->getData()['changes'], 'groups' => $preparedGroups]);
	}

	/**
	 * @return list<array{permissionId: string, tableLinks: mixed, tableCodes: string[]}> The groups of the table axis
	 *     that carry changes of the links.
	 */
	private static function collectTableLinkGroups(array $accessRights): array
	{
		$groups = [];
		foreach ($accessRights as $permission)
		{
			$permissionId = is_array($permission) ? (string)($permission['id'] ?? '') : '';
			if (
				!PermissionDictionary::isTableGroupPermission($permissionId)
				&& !self::isTableGroupPlaceholder($permissionId)
			)
			{
				continue;
			}

			// only no changes at all is skipped: any other value goes to normalize(), which refuses what is not a list
			$group = $permission['additionalRightData']['group'] ?? null;
			if (!is_array($group) || !array_key_exists('tableLinks', $group) || $group['tableLinks'] === [])
			{
				continue;
			}

			$tableCodes = is_array($group['tableCodes'] ?? null) ? $group['tableCodes'] : [];
			$groups[] = [
				'permissionId' => $permissionId,
				'tableLinks' => $group['tableLinks'],
				'tableCodes' => array_values(array_filter(
					array_map(static fn($code): string => is_scalar($code) ? (string)$code : '', $tableCodes),
					static fn(string $code): bool => $code !== '',
				)),
			];
		}

		return $groups;
	}

	/**
	 * A change is made through the group of its table: the group must hold the table before the save or after it.
	 * A change that came in a group without its table is left out and is refused by the service.
	 * The composition after the save is the one of the payload only for a group the save writes: one that is
	 * stored or one it creates. A group the storage does not know is skipped by the save, so it holds nothing.
	 *
	 * @param array $tableLinkGroups The groups of prepareTableLinkChanges().
	 * @param array<string, array{id: string, name: string}> $tableGroupMap Groups created by the save, by
	 *        placeholder.
	 *
	 * @return string[] The tables of the changes that every group they came in holds, before the save or after it.
	 */
	private static function buildTablesInLinkGroups(array $tableLinkGroups, array $tableGroupMap): array
	{
		$groupIds = [];
		foreach ($tableLinkGroups as $group)
		{
			if (PermissionDictionary::isTableGroupPermission($group['permissionId']))
			{
				$groupIds[] = PermissionDictionary::getTableGroupIdFromPermission($group['permissionId']);
			}
		}

		$codesBefore = [];
		$existingGroupIds = [];
		if (!empty($groupIds))
		{
			$existingGroupIds = array_keys(self::getTableGroupTypes(array_unique($groupIds)));
			$rows = TableGroupBindingTable::getList([
				'select' => ['GROUP_ID', 'TABLE_CODE'],
				'filter' => ['@GROUP_ID' => array_unique($groupIds)],
			]);
			while ($row = $rows->fetch())
			{
				$codesBefore[(int)$row['GROUP_ID']][] = (string)$row['TABLE_CODE'];
			}
		}

		// the composition is indexed once per group, a change keeps only whether its table is in it
		$inside = [];
		$outside = [];
		$existingGroupIds = array_flip($existingGroupIds);
		foreach ($tableLinkGroups as $group)
		{
			$permissionId = $group['permissionId'];
			$isInComposition = array_flip($group['tableCodes']);
			if (!isset($tableGroupMap[$permissionId]) && PermissionDictionary::isTableGroupPermission($permissionId))
			{
				$groupId = PermissionDictionary::getTableGroupIdFromPermission($permissionId);
				$isInComposition = isset($existingGroupIds[$groupId])
					? $isInComposition + array_flip($codesBefore[$groupId] ?? [])
					: []
				;
			}

			foreach ($group['changedTableCodes'] as $tableCode)
			{
				if (isset($isInComposition[$tableCode]))
				{
					$inside[$tableCode] = true;
				}
				else
				{
					$outside[$tableCode] = true;
				}
			}
		}

		return array_map('strval', array_keys(array_diff_key($inside, $outside)));
	}

	/**
	 * The stored cells of the source axis that grant something, keyed as "<role id>:S<source id>".
	 * The matrix sends it back with the save, so the save tells the cells the person edited from the
	 * cells somebody else changed after the matrix was opened.
	 *
	 * @return array<string, int>
	 */
	public static function getSourceRightsSnapshot(): array
	{
		$snapshot = [];
		foreach (self::getStoredSourceValues() as $roleId => $cells)
		{
			foreach ($cells as $permissionId => $level)
			{
				if ($level !== SourceAccessLevel::None)
				{
					$snapshot[self::getSourceCellKey($roleId, $permissionId)] = $level->value;
				}
			}
		}

		return $snapshot;
	}

	/**
	 * Writes the cells of the source axis the person changed.
	 *
	 * With the snapshot of the opened matrix a cell counts as changed when its value differs from the
	 * snapshot: an untouched cell is never written, so a matrix opened before somebody else's save does
	 * not take that save back, and a row the person cannot edit does not refuse the save. Without the
	 * snapshot the payload is compared with the storage. The right is checked for every changed cell,
	 * and a single cell of a source the person does not manage refuses the whole save. With the axis off
	 * the cells are dropped, and the stored ones stay.
	 *
	 * @param array<int, array<string, mixed>> $sourceCells Values by the role id and the permission id.
	 * Without the confirmation a save that takes from the person the management of a changed source is
	 * refused with ERROR_SOURCE_MANAGE_LOSS and the titles of those sources, so the matrix can warn first.
	 *
	 * @param array<string, int>|null $sourceOriginals Snapshot of the opened matrix.
	 * @param bool $isManageLossConfirmed
	 *
	 * @return Result
	 */
	private function applySourceCells(
		array $sourceCells,
		?array $sourceOriginals = null,
		bool $isManageLossConfirmed = true,
	): Result
	{
		$result = new Result();

		$service = SourceAccessService::getInstance();
		if (empty($sourceCells) || !$service->isEnabled())
		{
			return $result;
		}

		$stored = self::getStoredSourceValues(array_keys($sourceCells));

		$changes = [];
		foreach ($sourceCells as $roleId => $cells)
		{
			foreach ($cells as $permissionId => $value)
			{
				$level = self::normalizeSourceValue($value);
				$sourceId = PermissionDictionary::getSourceIdFromPermission($permissionId);
				if ($level === null || $sourceId === null)
				{
					return $result->addError(new UserFacingError(
						(string)Loc::getMessage('BICONNECTOR_ACCESS_SOURCE_RIGHTS_INVALID_VALUE'),
					));
				}

				$storedLevel = $stored[$roleId][$permissionId] ?? SourceAccessLevel::None;
				$shownLevel = $sourceOriginals === null
					? $storedLevel
					: self::normalizeSourceValue($sourceOriginals[self::getSourceCellKey($roleId, $permissionId)] ?? null)
				;
				if ($shownLevel === $level || $storedLevel === $level)
				{
					continue;
				}

				if (!$service->isAxisSource($sourceId) || !$service->canManage($sourceId))
				{
					return $result->addError(new UserFacingError(
						(string)Loc::getMessage('BICONNECTOR_ACCESS_SOURCE_RIGHTS_DENIED'),
					));
				}

				$changes[] = [$roleId, $permissionId, $level];
			}
		}

		if (empty($changes))
		{
			return $result;
		}

		$insert = [];
		foreach ($changes as [$roleId, $permissionId, $level])
		{
			PermissionTable::deleteList([
				'=ROLE_ID' => $roleId,
				'=PERMISSION_ID' => $permissionId,
			]);

			// no row means no access, so the empty value is not stored
			if ($level !== SourceAccessLevel::None)
			{
				$insert[] = [
					'ROLE_ID' => $roleId,
					'PERMISSION_ID' => $permissionId,
					'VALUE' => $level->value,
				];
			}
		}

		RoleUtil::insertPermissions($insert);

		if (!$isManageLossConfirmed && !$service->isAdmin())
		{
			$changedSourceIds = array_values(array_unique(array_map(
				static fn(array $change): int => (int)PermissionDictionary::getSourceIdFromPermission($change[1]),
				$changes,
			)));
			$lostSourceIds = self::findSourcesWithoutManagement($changedSourceIds);
			if (!empty($lostSourceIds))
			{
				return $result->addError(new UserFacingError(
					(string)Loc::getMessage('BICONNECTOR_ACCESS_SOURCE_RIGHTS_MANAGE_LOSS'),
					self::ERROR_SOURCE_MANAGE_LOSS,
					[
						'sources' => self::getSourceTitles($lostSourceIds),
						'roles' => self::getRolesLosingManagement($changes, $lostSourceIds),
					],
				));
			}
		}

		SourceAccessService::resetCache();

		return $result;
	}

	/**
	 * Reads the rows just written: every changed source was managed by the person before the save, and
	 * the same save may have taken from the roles of the person the right to configure the rights.
	 *
	 * @param int[] $sourceIds
	 *
	 * @return int[] The sources the person would no longer manage by a role.
	 */
	private static function findSourcesWithoutManagement(array $sourceIds): array
	{
		$service = SourceAccessService::getInstance();
		$sourceIds = array_values(array_filter($sourceIds, static fn(int $sourceId): bool => $sourceId > 0));
		if (empty($sourceIds))
		{
			return [];
		}

		$managed = [];
		$roleIds = $service->getUserRoleIds();
		if (self::doRolesEditSourceRights($roleIds))
		{
			return [];
		}

		if (!empty($roleIds))
		{
			$rows = PermissionTable::getList([
				'select' => ['PERMISSION_ID', 'VALUE'],
				'filter' => [
					'@ROLE_ID' => $roleIds,
					'@PERMISSION_ID' => array_map(PermissionDictionary::getSourcePermissionId(...), $sourceIds),
				],
			]);
			while ($row = $rows->fetch())
			{
				if (SourceAccessLevel::fromStoredValue($row['VALUE']) === SourceAccessLevel::Manage)
				{
					$managed[(int)PermissionDictionary::getSourceIdFromPermission((string)$row['PERMISSION_ID'])] = true;
				}
			}
		}

		return array_values(array_filter($sourceIds, static fn(int $sourceId): bool => !isset($managed[$sourceId])));
	}

	/**
	 * The roles of the person the save takes the management of the lost sources from: the warning names
	 * them, since every member of such a role loses the management too.
	 *
	 * @param array<int, array{0: int, 1: string, 2: SourceAccessLevel}> $changes
	 * @param int[] $lostSourceIds
	 *
	 * @return string[]
	 */
	private static function getRolesLosingManagement(array $changes, array $lostSourceIds): array
	{
		$userRoleIds = SourceAccessService::getInstance()->getUserRoleIds();
		$roleIds = [];
		foreach ($changes as [$roleId, $permissionId, $level])
		{
			$sourceId = (int)PermissionDictionary::getSourceIdFromPermission($permissionId);
			if (
				$level !== SourceAccessLevel::Manage
				&& in_array($sourceId, $lostSourceIds, true)
				&& in_array((int)$roleId, $userRoleIds, true)
			)
			{
				$roleIds[(int)$roleId] = true;
			}
		}

		if (empty($roleIds))
		{
			return [];
		}

		$names = [];
		$rows = RoleTable::getList([
			'select' => ['NAME'],
			'filter' => ['@ID' => array_keys($roleIds)],
			'order' => ['ID' => 'ASC'],
		]);
		while ($row = $rows->fetch())
		{
			$names[] = (string)(RoleDictionary::getRoleName($row['NAME']) ?? $row['NAME']);
		}

		return $names;
	}

	/**
	 * @param int[] $roleIds
	 *
	 * @return bool Whether the stored rights of the roles let configure the rights of every source.
	 */
	private static function doRolesEditSourceRights(array $roleIds): bool
	{
		if (empty($roleIds))
		{
			return false;
		}

		$row = PermissionTable::getList([
			'select' => ['ID'],
			'filter' => [
				'@ROLE_ID' => $roleIds,
				'@PERMISSION_ID' => [
					(string)PermissionDictionary::BIC_SETTINGS_EDIT_RIGHTS,
					(string)PermissionDictionary::BIC_SETTINGS_EDIT_SOURCE_RIGHTS,
				],
				'=VALUE' => PermissionDictionary::VALUE_YES,
			],
			'limit' => 1,
		])->fetch();

		return (bool)$row;
	}

	/**
	 * @param int[] $sourceIds
	 *
	 * @return string[]
	 */
	private static function getSourceTitles(array $sourceIds): array
	{
		$rows = ExternalSourceTable::getList([
			'select' => ['TITLE'],
			'filter' => ['@ID' => $sourceIds],
			'order' => ['TITLE' => 'ASC'],
		])->fetchAll();

		return array_map('strval', array_column($rows, 'TITLE'));
	}

	/**
	 * The person agreed to lose the management of sources: the next save of this matrix goes through.
	 *
	 * @param string $token Token of the matrix, see storeSourceRightsSnapshot().
	 *
	 * @return void
	 */
	public static function confirmSourceManageLoss(string $token): void
	{
		$session = Application::getInstance()->getSession();
		$confirmed = is_array($session[self::MANAGE_LOSS_SESSION_KEY] ?? null) ? $session[self::MANAGE_LOSS_SESSION_KEY] : [];
		$confirmed[$token] = true;
		$session[self::MANAGE_LOSS_SESSION_KEY] = array_slice($confirmed, -self::SNAPSHOT_SESSION_LIMIT, null, true);
	}

	/**
	 * @param string $token
	 *
	 * @return bool Whether the loss was confirmed; the confirmation serves one save.
	 */
	public static function consumeSourceManageLossConfirmation(string $token): bool
	{
		$session = Application::getInstance()->getSession();
		$confirmed = $session[self::MANAGE_LOSS_SESSION_KEY] ?? null;
		if (!is_array($confirmed) || !isset($confirmed[$token]))
		{
			return false;
		}

		unset($confirmed[$token]);
		$session[self::MANAGE_LOSS_SESSION_KEY] = $confirmed;

		return true;
	}

	/**
	 * Keeps the snapshot of an opened matrix in the session under a token of the page, so that it can be
	 * replaced after every save: the matrix stays open and shows the saved values from then on.
	 *
	 * @param string|null $token Null starts a new matrix.
	 *
	 * @return string The token of the matrix.
	 */
	public static function storeSourceRightsSnapshot(?string $token = null): string
	{
		$token ??= Random::getString(16);
		$session = Application::getInstance()->getSession();
		$snapshots = is_array($session[self::SNAPSHOT_SESSION_KEY] ?? null) ? $session[self::SNAPSHOT_SESSION_KEY] : [];
		unset($snapshots[$token]);
		$snapshots[$token] = self::getSourceRightsSnapshot();
		$session[self::SNAPSHOT_SESSION_KEY] = array_slice($snapshots, -self::SNAPSHOT_SESSION_LIMIT, null, true);

		return $token;
	}

	/**
	 * @param string $token
	 *
	 * @return array<string, int>|null Null for an unknown token.
	 */
	public static function getStoredSourceRightsSnapshot(string $token): ?array
	{
		$snapshots = Application::getInstance()->getSession()[self::SNAPSHOT_SESSION_KEY] ?? null;
		$snapshot = is_array($snapshots) ? ($snapshots[$token] ?? null) : null;

		return is_array($snapshot) ? $snapshot : null;
	}

	private static function getSourceCellKey(int $roleId, string $permissionId): string
	{
		return $roleId . ':' . $permissionId;
	}

	/**
	 * @param int[]|null $roleIds Null reads every role.
	 *
	 * @return array<int, array<string, SourceAccessLevel>>
	 */
	private static function getStoredSourceValues(?array $roleIds = null): array
	{
		$stored = [];
		$filter = ['%=PERMISSION_ID' => 'S%'];
		if ($roleIds !== null)
		{
			$filter['@ROLE_ID'] = $roleIds;
		}

		$rows = PermissionTable::getList([
			'select' => ['ROLE_ID', 'PERMISSION_ID', 'VALUE'],
			'filter' => $filter,
		]);
		while ($row = $rows->fetch())
		{
			$permissionId = (string)$row['PERMISSION_ID'];
			if (PermissionDictionary::isSourcePermission($permissionId))
			{
				$stored[(int)$row['ROLE_ID']][$permissionId] = SourceAccessLevel::fromStoredValue($row['VALUE']);
			}
		}

		return $stored;
	}

	/**
	 * The popup of the matrix sends every level it shows as a separate entry, so a list stands for its
	 * highest level; a scalar is a single level.
	 *
	 * @param mixed $value
	 *
	 * @return SourceAccessLevel|null Null for a value outside the axis.
	 */
	private static function normalizeSourceValue(mixed $value): ?SourceAccessLevel
	{
		if (is_array($value))
		{
			$highest = SourceAccessLevel::None;
			foreach ($value as $item)
			{
				$level = is_array($item) ? null : self::normalizeSourceValue($item);
				if ($level === null)
				{
					return null;
				}

				if ($level->isAtLeast($highest))
				{
					$highest = $level;
				}
			}

			return $highest;
		}

		if ($value === null || $value === '')
		{
			return SourceAccessLevel::None;
		}

		if (!is_scalar($value) || preg_match('/^\d$/D', (string)$value) !== 1)
		{
			return null;
		}

		return SourceAccessLevel::tryFrom((int)$value);
	}

	/**
	 * @param array $permissionSettings Roles with their rights.
	 *
	 * @return bool
	 */
	private static function hasSourceAxisCells(array $permissionSettings): bool
	{
		foreach ($permissionSettings as $setting)
		{
			foreach (is_array($setting['accessRights'] ?? null) ? $setting['accessRights'] : [] as $permission)
			{
				if (is_array($permission) && self::isSourceAxisCell((string)($permission['id'] ?? '')))
				{
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Every id that starts as a source cell is taken out of the ordinary save, a malformed one included:
	 * left there, it would land in PERMISSION_ID as a string of its own.
	 *
	 * @param string $permissionId
	 *
	 * @return bool
	 */
	private static function isSourceAxisCell(string $permissionId): bool
	{
		return str_starts_with($permissionId, 'S') && !is_numeric($permissionId);
	}

	/**
	 * Stored export of reports the matrix could not show: while the function is off the operation is
	 * left out of the report group popup, which then sends the cell without it.
	 *
	 * The export is kept on a cell the matrix still grants something on; a cell set to "no access" drops
	 * it along with the rest. A cell the payload does not carry is not rewritten at all, so its export
	 * stays as stored without help.
	 *
	 * @param array $permissionSettings Roles of the save with their rights, the ids already resolved.
	 * @param int[] $newRoleIds Roles the save has just created: they have nothing stored to keep.
	 *
	 * @return array<int, array> Rights to write in addition, by role id, in the format of the payload.
	 */
	private function getHiddenDashboardExportRows(array $permissionSettings, array $newRoleIds): array
	{
		if (($this->isDashboardExportEnabled)())
		{
			return [];
		}

		$sentValues = [];
		foreach ($permissionSettings as $setting)
		{
			$roleId = (int)($setting['id'] ?? 0);
			if ($roleId <= 0 || in_array($roleId, $newRoleIds, true) || !is_array($setting['accessRights'] ?? null))
			{
				continue;
			}

			foreach ($setting['accessRights'] as $accessRight)
			{
				$permissionId = (string)($accessRight['id'] ?? '');
				if (PermissionDictionary::isDashboardGroupPermission($permissionId))
				{
					$sentValues[$roleId][$permissionId][] = (int)($accessRight['value'] ?? 0);
				}
			}
		}

		if (!$sentValues)
		{
			return [];
		}

		$rows = [];
		$storedRows = PermissionTable::getList([
			'select' => ['ROLE_ID', 'PERMISSION_ID'],
			'filter' => [
				'@ROLE_ID' => array_keys($sentValues),
				'=VALUE' => PermissionDictionary::BIC_DASHBOARD_EXPORT,
			],
		]);
		foreach ($storedRows as $storedRow)
		{
			$roleId = (int)$storedRow['ROLE_ID'];
			$permissionId = (string)$storedRow['PERMISSION_ID'];
			if (!PermissionDictionary::isDashboardGroupPermission($permissionId))
			{
				continue;
			}

			$values = $sentValues[$roleId][$permissionId] ?? [];
			if (
				!array_diff($values, [0])
				|| in_array(PermissionDictionary::BIC_DASHBOARD_EXPORT, $values, true)
				|| in_array(PermissionDictionary::VALUE_VARIATION_ALL, $values, true)
			)
			{
				continue;
			}

			$rows[$roleId][] = [
				'id' => $permissionId,
				'value' => PermissionDictionary::BIC_DASHBOARD_EXPORT,
			];
		}

		return $rows;
	}

	private static function isTableAxisCell(string $permissionId): bool
	{
		return
			$permissionId === (string)PermissionDictionary::BIC_SETTINGS_EDIT_TABLE_RIGHTS
			|| PermissionDictionary::isTableGroupPermission($permissionId)
			|| str_starts_with($permissionId, self::TABLE_GROUP_PLACEHOLDER_PREFIX)
		;
	}

	/**
	 * @param array $accessRights Rights of the matrix or of one role.
	 *
	 * @return array The rights without the cells of roles and tables and without their links to row rules.
	 */
	private static function dropTableCellRights(array $accessRights): array
	{
		return array_values(array_filter(
			$accessRights,
			static fn($accessRight): bool => !is_array($accessRight)
				|| !PermissionDictionary::collidesWithTableCellOrRulePermission((string)($accessRight['id'] ?? '')),
		));
	}

	/**
	 * @param array $accessRights Cells of the matrix.
	 *
	 * @return array The cells without the ones of the table axis, placeholders of new groups included.
	 */
	private static function dropTableAxisCells(array $accessRights): array
	{
		return array_values(array_filter(
			$accessRights,
			static fn($accessRight): bool => !is_array($accessRight)
				|| !self::isTableAxisCell((string)($accessRight['id'] ?? '')),
		));
	}


	/**
	 * Drops the rights granted on a table group that stayed unresolved.
	 *
	 * Everything the creation branch above resolved arrives here under a real id and is left alone;
	 * what remained a placeholder is what the branch does not take apart - a right whose group nobody
	 * declared. Such a right is dropped, because a placeholder must not reach PERMISSION_ID as a
	 * string of its own, and the rest of the role is left as it came.
	 *
	 * @param array $permissionSettings
	 *
	 * @return array
	 */
	private static function dropUnresolvedTableGroupRights(array $permissionSettings): array
	{
		foreach ($permissionSettings as &$setting)
		{
			if (!isset($setting['accessRights']) || !is_array($setting['accessRights']))
			{
				continue;
			}

			// the type of an element is not declared on purpose: a payload where it is not an array
			// would raise a TypeError, and that is an Error, not an Exception the save catches
			$setting['accessRights'] = array_values(array_filter(
				$setting['accessRights'],
				static fn($accessRight): bool => !is_array($accessRight) || !self::isTableGroupPlaceholder(
					(string)($accessRight['id'] ?? ''),
				),
			));
		}
		unset($setting);

		return $permissionSettings;
	}

	/**
	 * Tells whether the id is one the matrix gave a table group it has drawn but nobody has created.
	 *
	 * The creation branch and the filter share the recognizer so that their areas meet without a gap:
	 * whatever the branch resolved is no placeholder by the time the filter looks at it.
	 *
	 * @param string $permissionId
	 *
	 * @return bool
	 */
	private static function isTableGroupPlaceholder(string $permissionId): bool
	{
		return str_starts_with($permissionId, self::TABLE_GROUP_PLACEHOLDER_PREFIX);
	}

	/**
	 * Creates the table groups the matrix declared under a placeholder.
	 *
	 * Called from inside the transaction of the save and opens none of its own: a rollback of a
	 * nested transaction returns to a savepoint instead of undoing the whole save. A refusal of the
	 * creation is returned for the caller to roll back by - a group of a save that failed later must
	 * not stay behind.
	 *
	 * Neither the type nor the id of the payload is read: only a custom group is born this way, and
	 * an existing group has nothing to be taken over by, since the creation always adds a row.
	 *
	 * @param array $accessRights
	 *
	 * @return Result Data: ['map' => array<string, array{id: string, name: string}>] - permission id
	 *                and name of the created group, by the placeholder it was declared under.
	 */
	private function createDeclaredTableGroups(array $accessRights): Result
	{
		$result = new Result();

		$map = [];
		foreach (self::collectDeclaredTableGroups($accessRights) as $placeholderId => $group)
		{
			$name = self::resolveDeclaredGroupName($group);

			$createResult = TableGroupService::createCustomGroup($name);
			if (!$createResult->isSuccess())
			{
				return $result->addErrors($createResult->getErrors());
			}

			$groupId = (int)$createResult->getData()['id'];
			$map[$placeholderId] = [
				'id' => PermissionDictionary::getTableGroupPermissionId($groupId),
				'name' => $name,
			];
		}

		return $result->setData(['map' => $map]);
	}

	/**
	 * Collects the groups the matrix declared along with the rights of the table axis.
	 *
	 * A declaration is a placeholder right carrying a group object; the name is no condition of one,
	 * since a group the administrator has added is created whatever the matrix called it. The
	 * collection goes into a map by the placeholder, so a placeholder declared by several rights at
	 * once gives one group and not one per row.
	 *
	 * @param array $accessRights
	 *
	 * @return array<string, array> Group objects by the placeholder they were declared under.
	 */
	private static function collectDeclaredTableGroups(array $accessRights): array
	{
		$groups = [];
		foreach ($accessRights as $permission)
		{
			$permissionId = (string)($permission['id'] ?? '');
			if (!self::isTableGroupPlaceholder($permissionId))
			{
				continue;
			}

			$group = $permission['additionalRightData']['group'] ?? null;
			if (!is_array($group))
			{
				continue;
			}

			$groups[$permissionId] = $group;
		}

		return $groups;
	}

	/**
	 * Tells the name the declared group is created with.
	 *
	 * A declaration that named no group is not a reason to refuse: the creation rejects an empty
	 * name, and a refusal would undo the whole matrix because of a single cell.
	 *
	 * @param array $group
	 *
	 * @return string
	 */
	private static function resolveDeclaredGroupName(array $group): string
	{
		$name = is_string($group['name'] ?? null) ? trim($group['name']) : '';

		return $name === '' ? self::generateDefaultTableGroupName() : $name;
	}

	/**
	 * Builds a default name for a group the matrix declared without one.
	 *
	 * The number is the first one free among the names the groups hold right now, and it is free at
	 * the moment of the creation and not forever: names of table groups are unique neither in the
	 * schema nor by their meaning. Several unnamed declarations of one save still get numbers of
	 * their own, because every group is written before the next name is built.
	 *
	 * The number of attempts is bound on purpose: a phrase whose translation lost the substitution
	 * repeats one and the same name, and an endless search would hold the transaction of the save
	 * for as long as the worker lives. The name the search ends with is taken by some group already,
	 * which costs a name shared by two groups and no more - the id is what tells them apart.
	 *
	 * @return string
	 */
	private static function generateDefaultTableGroupName(): string
	{
		$rows = TableGroupTable::getList(['select' => ['NAME']])->fetchAll();
		$takenNames = array_fill_keys(array_column($rows, 'NAME'), true);

		$name = '';
		for ($number = 1; $number <= self::DEFAULT_NAME_ATTEMPTS; $number++)
		{
			$name = self::buildDefaultTableGroupName($number);
			if (!isset($takenNames[$name]))
			{
				break;
			}
		}

		return $name;
	}

	/**
	 * Builds the name of the number given, of the phrase or of the last resort.
	 *
	 * The creation rejects an empty name and its refusal undoes the whole matrix, so the name must
	 * not depend on the phrase being there: the portal whose language it never reached answers with
	 * nothing at all.
	 *
	 * @param int $number
	 *
	 * @return string
	 */
	private static function buildDefaultTableGroupName(int $number): string
	{
		$name = trim((string)Loc::getMessage(
			'BICONNECTOR_ACCESS_TABLE_GROUP_DEFAULT_NAME',
			['#NUMBER#' => $number],
		));

		return $name === '' ? self::DEFAULT_NAME_FALLBACK . ' ' . $number : $name;
	}

	/**
	 * Puts the id and the name of the created group in place of the placeholder it was declared under.
	 *
	 * A right the map says nothing about is left as it came: a placeholder nobody declared is no key
	 * of the map, and reading the map by it would be an access to a missing one.
	 *
	 * The name goes back into the payload because the application below reads it from there and
	 * renames the group by it. Left as it came, a declaration that named no group would be renamed to
	 * that very emptiness - and the refusal of the rename would undo the whole save.
	 *
	 * @param array $rights
	 * @param array<string, array{id: string, name: string}> $map
	 *
	 * @return array
	 */
	private static function rewriteTableGroupPlaceholders(array $rights, array $map): array
	{
		foreach ($rights as &$right)
		{
			$permissionId = (string)($right['id'] ?? '');
			if (!isset($map[$permissionId]))
			{
				continue;
			}

			$right['id'] = $map[$permissionId]['id'];

			if (is_array($right['additionalRightData']['group'] ?? null))
			{
				$right['additionalRightData']['group']['name'] = $map[$permissionId]['name'];
			}
		}
		unset($right);

		return $rights;
	}

	/**
	 * Rewrites the placeholders on the side of the request the permission rows are built from.
	 *
	 * @param array $permissionSettings
	 * @param array<string, array{id: string, name: string}> $map
	 *
	 * @return array
	 */
	private static function rewriteTableGroupPlaceholdersInSettings(array $permissionSettings, array $map): array
	{
		foreach ($permissionSettings as &$setting)
		{
			if (!isset($setting['accessRights']) || !is_array($setting['accessRights']))
			{
				continue;
			}

			$setting['accessRights'] = self::rewriteTableGroupPlaceholders($setting['accessRights'], $map);
		}
		unset($setting);

		return $permissionSettings;
	}

	/**
	 * Applies the name and the composition the matrix sends along with the rights of the table axis.
	 *
	 * Called from inside the transaction of the save and opens none of its own: a rollback of a
	 * nested transaction returns to a savepoint instead of undoing the whole save. Caches are not
	 * reset here either - that belongs to the write boundary the changes go through.
	 *
	 * A group the storage knows nothing about is passed over in silence: the id arrives from the
	 * matrix and may outlive the group itself, and an error here would bring down the save of the
	 * whole matrix because of a row the client sent along unchanged. A rename stays the privilege of
	 * a custom group, so the name of a system group is passed over the same way, while its
	 * composition is applied.
	 *
	 * The composition of a group the matrix mentions is always rewritten from the payload, whatever
	 * type the group is of, the same way the dashboard axis does it above.
	 *
	 * @param array $accessRights
	 *
	 * @return Result Data: ['isCompositionClaimed' => bool, 'isChanged' => bool].
	 *                isCompositionClaimed - whether the payload claims a composition, that is
	 *                whether a right of the table axis arrived with a declared group. The claim
	 *                stands on the declared group and not on the tableCodes key: the matrix travels
	 *                as a form body, where an empty composition has no shape of its own and takes
	 *                the key away with it.
	 *                isChanged - whether a rename or a bindings replacement actually changed a
	 *                declared group, used by the caller to decide whether the caches need a reset.
	 */
	private function applyTableGroupChanges(array $accessRights): Result
	{
		// the data of the result is written by one setData() at the end of the method and nowhere
		// else: setData() replaces the whole array, so a second one in an early return would drop
		// the keys of the first - including the keys a neighbouring piece may add to this result

		$result = new Result();

		$groups = [];
		foreach ($accessRights as $permission)
		{
			$permissionId = (string)($permission['id'] ?? '');
			if (!PermissionDictionary::isTableGroupPermission($permissionId))
			{
				continue;
			}

			$group = $permission['additionalRightData']['group'] ?? null;
			if (!is_array($group))
			{
				continue;
			}

			$groups[PermissionDictionary::getTableGroupIdFromPermission($permissionId)] = $group;
		}

		$isChanged = false;
		$groupTypes = empty($groups) ? [] : self::getTableGroupTypes(array_keys($groups));

		foreach ($groups as $groupId => $group)
		{
			if (!isset($groupTypes[$groupId]))
			{
				continue;
			}

			$isCustomGroup = $groupTypes[$groupId] === TableGroupTable::GROUP_TYPE_CUSTOM;
			if ($isCustomGroup && isset($group['name']) && is_string($group['name']))
			{
				$renameResult = TableGroupService::renameCustomGroupWithinTransaction($groupId, $group['name']);
				if (!$renameResult->isSuccess())
				{
					return $result->addErrors($renameResult->getErrors());
				}

				$isChanged = $isChanged || $renameResult->getData()['isChanged'];
			}

			// the group object carries its whole composition, so a missing key is an empty one:
			// the matrix travels as a form body, where an empty array has no representation at all
			$tableCodes = is_array($group['tableCodes'] ?? null) ? $group['tableCodes'] : [];

			// the save holds a transaction already, and a second one under it would be nested: a
			// savepoint on MySQL, but a plain commit of everything on Oracle and MSSQL
			$bindingResult = TableGroupService::replaceGroupBindingsWithinTransaction($groupId, $tableCodes);
			if (!$bindingResult->isSuccess())
			{
				return $result->addErrors($bindingResult->getErrors());
			}

			$isChanged = $isChanged || $bindingResult->getData()['isChanged'];
		}

		return $result->setData(['isCompositionClaimed' => !empty($groups), 'isChanged' => $isChanged]);
	}

	/**
	 * Reads the type of every group the storage holds among the given ones.
	 *
	 * The type comes from the storage and never from the payload: a client calling a system group
	 * custom would otherwise rename it. A group the answer leaves out is one the storage knows
	 * nothing about.
	 *
	 * @param int[] $groupIds
	 *
	 * @return array<int, string> Type of the group, by its id.
	 */
	private static function getTableGroupTypes(array $groupIds): array
	{
		$rows = TableGroupTable::getList([
			'select' => ['ID', 'TYPE'],
			'filter' => ['@ID' => $groupIds],
		])->fetchAll();

		return array_column($rows, 'TYPE', 'ID');
	}

	/**
	 * @param string $name Role name.
	 * @param int|null $roleId Role identification number.
	 *
	 * @return Result
	 */
	public function saveRole(string $name, ?int $roleId = null): Result
	{
		$result = new Result();

		if (empty($name))
		{
			$errorMessage = Loc::getMessage('BICONNECTOR_ACCESS_SAVE_ROLE_ERROR_NO_NAME');
			$result->addError(new UserFacingError($errorMessage));

			return $result;
		}
		$nameField = [
			'NAME' => Encoding::convertEncodingToCurrent($name),
		];

		try
		{
			$role = $roleId
				? RoleTable::update($roleId, $nameField)
				: RoleTable::add($nameField)
			;
		}
		catch (\Exception $e)
		{
			$result->addError(new Error('Role adding failed'));
			\CEventLog::add([
				'SEVERITY' => 'ERROR',
				'AUDIT_TYPE_ID' => self::DB_ERROR_KEY,
				'MODULE_ID' => 'biconnector',
				'DESCRIPTION' => "Error role adding. Role id: {$roleId}. Role name: {$name}. Exception: {$e->getMessage()}",
			]);

			return $result;
		}

		if (!$role->isSuccess())
		{
			return $result->addErrors($role->getErrors());
		}
		$result->setData(['id' => $role->getId()]);

		return $result;
	}

	/**
	 * Deletes a role by id.
	 * @param int $roleId
	 *
	 * @return Result
	 * @throws SqlQueryException
	 */
	public function deleteRole(int $roleId): Result
	{
		$result = new Result();
		$connection = Application::getConnection();
		try
		{
			$connection->startTransaction();

			PermissionTable::deleteList(['=ROLE_ID' => $roleId]);
			$this->roleRelationService->deleteRoleRelations($roleId);
			RoleTable::delete($roleId);

			$connection->commitTransaction();

			PermissionCacheResetNotifier::notifyChanged();
		}
		catch (\Exception $e)
		{
			$connection->rollbackTransaction();
			\CEventLog::add([
				'SEVERITY' => 'ERROR',
				'AUDIT_TYPE_ID' => self::DB_ERROR_KEY,
				'MODULE_ID' => 'biconnector',
				'DESCRIPTION' => "Error role deleting. Role id: {$roleId}. Exception: {$e->getMessage()}",
			]);
			$result->addError(new Error('Role deleting failed.'));

			return $result;
		}

		return $result;
	}

	public function deletePermissionsByDashboard(int $dashboardId): void
	{
		if ($dashboardId > 0)
		{
			PermissionTable::deleteList([
				'=VALUE' => $dashboardId,
				'@PERMISSION_ID' => array_values(ActionDictionary::getDashboardPermissionsMap()),
			]);
		}
	}

	/**
	 * Deletes the rights granted on a table group, whatever role holds them.
	 *
	 * No transaction of its own: the deletion of a group and the deletion of its rights make one
	 * change, and the transaction that holds them together belongs to the caller.
	 *
	 * @param int $groupId
	 *
	 * @return void
	 */
	public function deletePermissionsByTableGroup(int $groupId): void
	{
		if ($groupId > 0)
		{
			PermissionTable::deleteList([
				'=PERMISSION_ID' => PermissionDictionary::getTableGroupPermissionId($groupId),
			]);
		}
	}
}
