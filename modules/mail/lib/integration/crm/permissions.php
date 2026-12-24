<?php

namespace Bitrix\Mail\Integration\Crm;

use Bitrix\Main\Loader;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;

class Permissions
{
	private static ?Permissions $instance = null;
	private bool $isCrmInstalled;

	public static function getInstance(): self
	{
		if (!isset(self::$instance))
		{
			self::$instance = new self;
		}

		return self::$instance;
	}

	public function hasAccessToCrm(?int $userId = null): bool
	{
		return $this->isCrmInstalled && Container::getInstance()->getUserPermissions($userId)->entityType()->canReadSomeItemsInCrm();
	}

	/**
	 * Whether the user may read the given CRM entity. Incorrect entity type /
	 * id pairs yield false, so the caller may pass client-supplied values.
	 */
	public function canReadEntity(int $entityTypeId, int $entityId, ?int $userId = null): bool
	{
		if (!$this->isCrmInstalled)
		{
			return false;
		}

		$identifier = ItemIdentifier::createByParams($entityTypeId, $entityId);
		if ($identifier === null)
		{
			return false;
		}

		return Container::getInstance()->getUserPermissions($userId)->item()->canReadItemIdentifier($identifier);
	}

	public function canEditExclusionItems(?int $userId = null): bool
	{
		return $this->isCrmInstalled && Container::getInstance()->getUserPermissions($userId)->exclusion()->canEditItems();
	}

	/**
	 * Without an activity the answer is about activities in general, as it always was. For a given
	 * activity, a CRM module released before the activity permissions facade is asked by the bindings of
	 * the activity; without either way the activity is not deletable.
	 */
	public function canDeleteActivity(?int $userId = null, ?int $activityId = null): bool
	{
		if (!$this->isCrmInstalled)
		{
			return false;
		}

		if ($activityId === null)
		{
			return Container::getInstance()->getUserPermissions($userId)->entityType()->canDeleteItems(
				\CCrmOwnerType::Activity,
			);
		}

		if ($activityId <= 0)
		{
			return false;
		}

		$userPermissions = $this->getUserPermissions($userId);
		if (method_exists($userPermissions, 'activity'))
		{
			$activityPermissions = $userPermissions->activity();
			if (method_exists($activityPermissions, 'canDelete'))
			{
				return $activityPermissions->canDelete($activityId);
			}
		}

		return $this->canDeleteActivityByBindings($activityId, $userId);
	}

	protected function getUserPermissions(?int $userId): object
	{
		return Container::getInstance()->getUserPermissions($userId);
	}

	private function canDeleteActivityByBindings(int $activityId, ?int $userId): bool
	{
		if (
			!method_exists(\CCrmActivity::class, 'GetByID')
			|| !method_exists(\CCrmActivity::class, 'CheckItemDeletePermission')
		)
		{
			return false;
		}

		$activity = \CCrmActivity::GetByID($activityId, false);
		if (!is_array($activity))
		{
			return false;
		}

		$crmPermissions = $userId !== null
			? \CCrmPerms::GetUserPermissions($userId)
			: \CCrmPerms::GetCurrentUserPermissions()
		;

		return (bool)\CCrmActivity::CheckItemDeletePermission($activity, $crmPermissions);
	}

	public function __construct()
	{
		$this->isCrmInstalled = Loader::includeModule('crm');
	}
}

