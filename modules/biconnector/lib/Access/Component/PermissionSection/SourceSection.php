<?php

namespace Bitrix\BIConnector\Access\Component\PermissionSection;

use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Component\PermissionConfig;
use Bitrix\BIConnector\Access\Permission\PermissionDictionary;
use Bitrix\BIConnector\Access\Service\SourceAccessService;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalSourceTable;
use Bitrix\Main\Localization\Loc;

/**
 * Section of the source rights: one row per external source of the axis.
 *
 * The section is opened by the right to configure the access to sources and by the management of a
 * single source as well: a manager of a source edits the rows of the sources he manages, the other rows
 * are drawn locked.
 */
final class SourceSection extends BaseSection
{
	// types with an icon of their own in /bitrix/images/biconnector/database-connections/
	private const ICON_TYPES = ['1c', 'mysql', 'pgsql', 'clickhouse'];

	public function getCode(): string
	{
		return PermissionConfig::SECTION_SOURCE_RIGHTS;
	}

	public function canEdit(): bool
	{
		return SourceAccessService::getInstance()->canOpenSourceRights();
	}

	public function getRights(): array
	{
		$rights = [];
		foreach (array_keys(PermissionDictionary::getSourcePermissions()) as $permissionId)
		{
			if ($this->ownsPermissionId($permissionId))
			{
				$rights[] = PermissionDictionary::getPermission($permissionId);
			}
		}

		$rights = $this->withIcons($rights);

		$service = SourceAccessService::getInstance();
		if ($service->canEditSourceRights())
		{
			return $rights;
		}

		$manageable = [];
		foreach ($service->getManageableSourceIds() as $sourceId)
		{
			$manageable[PermissionDictionary::getSourcePermissionId($sourceId)] = true;
		}

		Loc::loadMessages(dirname(__DIR__) . '/PermissionConfig.php');
		$hint = (string)Loc::getMessage('BICONNECTOR_CONFIG_PERMISSION_SOURCE_LOCK_HINT');

		return $this->withRowLocks($rights, $manageable, $hint);
	}

	/**
	 * A source the person cannot use is not shown anywhere (AC-010): neither its row nor the values of the
	 * roles in it are given to the screen, and a payload carrying them is not saved.
	 */
	public function ownsPermissionId(int|string $permissionId): bool
	{
		if (!is_string($permissionId) || !PermissionDictionary::isSourcePermission($permissionId))
		{
			return false;
		}

		$service = SourceAccessService::getInstance();

		return
			$service->canEditSourceRights()
			|| $service->canUse((int)PermissionDictionary::getSourceIdFromPermission($permissionId))
		;
	}

	protected function getEditAction(): string
	{
		return ActionDictionary::ACTION_BIC_SETTINGS_EDIT_SOURCE_RIGHTS;
	}

	/**
	 * A locked row opens no popup and cannot be removed: the save would refuse the change as a whole.
	 *
	 * @param array $rights
	 * @param array<string, true> $manageable
	 * @param string $hint
	 *
	 * @return array
	 */
	private function withRowLocks(array $rights, array $manageable, string $hint): array
	{
		foreach ($rights as $index => $right)
		{
			$isLocked = !isset($manageable[$right['id']]);
			$rights[$index]['isLocked'] = $isLocked;
			$rights[$index]['lockHint'] = $isLocked ? $hint : null;
			if (!$isLocked)
			{
				continue;
			}

			if (array_key_exists('isClickable', $right))
			{
				$rights[$index]['isClickable'] = false;
			}
			if (array_key_exists('isDeletable', $right))
			{
				$rights[$index]['isDeletable'] = false;
			}
		}

		return $rights;
	}

	/**
	 * Adds the icon of the type to every row: the row shows the name of the source and its icon alone.
	 * The icon classes are styled by the template of the matrix.
	 *
	 * @param array $rights
	 *
	 * @return array
	 */
	private function withIcons(array $rights): array
	{
		$sourceIds = [];
		foreach ($rights as $right)
		{
			$sourceId = PermissionDictionary::getSourceIdFromPermission((string)$right['id']);
			if ($sourceId !== null)
			{
				$sourceIds[] = $sourceId;
			}
		}

		if (empty($sourceIds))
		{
			return $rights;
		}

		$types = array_column(
			ExternalSourceTable::getList([
				'select' => ['ID', 'TYPE'],
				'filter' => ['@ID' => $sourceIds],
			])->fetchAll(),
			'TYPE',
			'ID',
		);

		foreach ($rights as $index => $right)
		{
			$sourceId = PermissionDictionary::getSourceIdFromPermission((string)$right['id']);
			if ($sourceId === null || !isset($types[$sourceId]))
			{
				continue;
			}

			$type = in_array($types[$sourceId], self::ICON_TYPES, true) ? $types[$sourceId] : 'other';
			$rights[$index]['iconClass'] = 'biconnector-permissions-source-icon --' . $type;
		}

		return $rights;
	}
}
