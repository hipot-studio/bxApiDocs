<?php

namespace Bitrix\BIConnector\Controller;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Permission\PermissionDictionary;
use Bitrix\BIConnector\Access\Service\TableGroupService;
use Bitrix\BIConnector\Access\Service\TableLinkAccess;
use Bitrix\BIConnector\Access\TableGroup\TableGroupTable;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkChangeService;
use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkError;
use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkErrorPresenter;
use Bitrix\BIConnector\Public\Provider\TableLink\TableLinkEditorProvider;
use Bitrix\BIConnector\Superset\ActionFilter\BIConstructorAccess;
use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\Intranet\ActionFilter\IntranetUser;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

/**
 * Group management of the tables section.
 *
 * The controller writes nothing itself: every change goes through TableGroupService, which owns the
 * transaction and the reset of the caches. What belongs here is the single check of the right to
 * arrange the groups and the translation of the request of the popup into the calls of the service.
 */
class TableGroup extends Controller
{
	private const NEW_GROUP_ID_PREFIX = 'new_';

	protected function getDefaultPreFilters(): array
	{
		$additionalFilters = [
			new BIConstructorAccess(),
		];

		if (Loader::includeModule('intranet'))
		{
			$additionalFilters[] = new IntranetUser();
		}

		return [
			...parent::getDefaultPreFilters(),
			// Every action of the groups changes something or names the whole catalog: the section
			// asks for them by POST, and the address bar has no business carrying such a request.
			new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
			...$additionalFilters,
		];
	}

	/**
	 * Creates a group or renames an existing one and replaces its composition.
	 *
	 * @param array{id: string, name: string} $group Group of the popup; a group the client has just
	 *                                               drawn carries an id starting with "new_".
	 * @param string[] $tableCodes The whole composition of the group after the save.
	 * @param array $tableLinks Changes of the links between table rows of the group, saved with it.
	 * @return array{id: int}|null The identifier of the saved group; the popup goes on changing it.
	 */
	public function saveAction(array $group, array $tableCodes = [], array $tableLinks = []): ?array
	{
		// the flag of the links first, as biconnector.TableLink asks it: the answer does not depend on rights
		if (!empty($tableLinks) && !Feature::isTableLinksEnabled())
		{
			$this->addError(
				(new TableLinkErrorPresenter())->present(TableLinkError::create(TableLinkError::FEATURE_DISABLED)),
			);

			return null;
		}

		if (!$this->checkTableRightsAccess(!empty($tableLinks)))
		{
			return null;
		}

		$tableLinkChanges = [];
		$canWiden = false;
		if (!empty($tableLinks))
		{
			$changesResult = $this->prepareTableLinkChanges($tableLinks);
			if (!$changesResult->isSuccess())
			{
				$this->addErrors($changesResult->getErrors());

				return null;
			}

			$tableLinkChanges = $changesResult->getData()['changes'];
			$canWiden = (new TableLinkAccess())->canWiden((int)CurrentUser::get()->getId());
		}

		$name = trim((string)($group['name'] ?? ''));
		$groupId = $this->resolveGroupId((string)($group['id'] ?? ''));
		$isNewGroup = $groupId === null;

		$saveResult = TableGroupService::saveGroup(
			$groupId,
			$name,
			$tableCodes,
			$tableLinkChanges,
			$canWiden,
			empty($tableLinkChanges) ? null : $this->createTableLinkChangeService(),
		);
		if (!$saveResult->isSuccess())
		{
			$this->addErrors($saveResult->getErrors());

			return null;
		}

		$groupId = (int)$saveResult->getData()['id'];

		if ($isNewGroup)
		{
			// A group nobody can see is a group nobody can fill: the one who created it gets it at once.
			// The grant follows the one of the dashboard groups (Group::saveAction): the roles of the creator
			// that manage the rights get it, and an administrator without such a role grants nobody.
			AccessController::getCurrent()->getUser()->fillDefaultTableGroupAccess($groupId);
		}

		return ['id' => $groupId];
	}

	public function deleteAction(int $groupId): ?bool
	{
		if (!$this->checkTableRightsAccess())
		{
			return null;
		}

		$group = TableGroupTable::getById($groupId)->fetchObject();
		if ($group === null)
		{
			$this->addError(new UserFacingError(
				Loc::getMessage('BICONNECTOR_CONTROLLER_TABLE_GROUP_ERROR_NOT_FOUND') ?? '',
			));

			return null;
		}

		if ($group->getType() === TableGroupTable::GROUP_TYPE_SYSTEM)
		{
			$this->addError(new UserFacingError(
				Loc::getMessage('BICONNECTOR_CONTROLLER_TABLE_GROUP_ERROR_DELETE_SYSTEM') ?? '',
			));

			return null;
		}

		$deleteResult = TableGroupService::deleteCustomGroup($groupId);
		if (!$deleteResult->isSuccess())
		{
			$this->addErrors($deleteResult->getErrors());

			return null;
		}

		return true;
	}

	/**
	 * The groups, the catalog and the links of its tables the popup of the section is drawn from.
	 */
	public function loadSettingsDataAction(): ?array
	{
		if (!$this->checkTableRightsAccess())
		{
			return null;
		}

		$isTableLinksEnabled = Feature::isTableLinksEnabled();
		$tableLinks = $isTableLinksEnabled
			? $this->createTableLinkEditorProvider()->getCatalogLinks()
			: ['links' => [], 'tables' => []]
		;

		return [
			'groups' => TableGroupService::getGroups(),
			'tables' => TableGroupService::getTables(),
			'isTableLinksEnabled' => $isTableLinksEnabled,
			'canEditTableLinks' => $isTableLinksEnabled
				&& (new TableLinkAccess())->canEditInGroup((int)CurrentUser::get()->getId()),
			// Objects by the code of the table even when empty: an empty array would reach the client as a list.
			'tableLinks' => (object)$tableLinks['links'],
			'tableLinkTables' => (object)$tableLinks['tables'],
		];
	}

	protected function createTableLinkEditorProvider(): TableLinkEditorProvider
	{
		return new TableLinkEditorProvider();
	}

	protected function createTableLinkChangeService(): TableLinkChangeService
	{
		return new TableLinkChangeService();
	}

	/**
	 * The changes of the links need the flag and the right to the row rules on top of the right to arrange the
	 * groups: a refusal refuses the whole save, the changes are never dropped in silence.
	 *
	 * @return Result Data: ['changes' => array] of TableLinkChangeService::normalize().
	 */
	private function prepareTableLinkChanges(array $tableLinks): Result
	{
		$code = null;
		if (!Feature::isTableLinksEnabled())
		{
			$code = TableLinkError::FEATURE_DISABLED;
		}
		elseif (!(new TableLinkAccess())->canEditInGroup((int)CurrentUser::get()->getId()))
		{
			$code = TableLinkError::ACCESS_DENIED;
		}

		if ($code !== null)
		{
			return (new Result())->addError(
				(new TableLinkErrorPresenter())->present(TableLinkError::create($code)),
			);
		}

		return TableLinkChangeService::normalize($tableLinks);
	}

	/**
	 * @param bool $hasTableLinks The save brings changes of the links: without the right it is refused with the code
	 *     of the links, as biconnector.TableLink refuses.
	 */
	private function checkTableRightsAccess(bool $hasTableLinks = false): bool
	{
		// The tables live in the analytics workspace: a tariff without it has no section to arrange.
		if (!Feature::isExternalEntitiesEnabled())
		{
			$this->addError(new UserFacingError(
				Loc::getMessage('BICONNECTOR_CONTROLLER_TABLE_GROUP_ERROR_WORKSPACE_TARIFF') ?? '',
			));

			return false;
		}

		// The groups are arranged in either state of the axis; the rule tells which right arranges them.
		if (AccessController::getCurrent()->check(ActionDictionary::ACTION_BIC_TABLE_GROUP_MANAGE))
		{
			return true;
		}

		if ($hasTableLinks)
		{
			$this->addError(
				(new TableLinkErrorPresenter())->present(TableLinkError::create(TableLinkError::ACCESS_DENIED)),
			);

			return false;
		}

		$this->addError(new UserFacingError(
			Loc::getMessage('BICONNECTOR_CONTROLLER_TABLE_GROUP_ACCESS_ERROR_MODIFY') ?? '',
		));

		return false;
	}

	/**
	 * @return int|null Null means the group is being created right now.
	 */
	private function resolveGroupId(string $groupIdCode): ?int
	{
		if ($groupIdCode === '' || str_starts_with($groupIdCode, self::NEW_GROUP_ID_PREFIX))
		{
			return null;
		}

		$groupId = PermissionDictionary::getTableGroupIdFromPermission($groupIdCode);

		return $groupId > 0 ? $groupId : null;
	}
}
