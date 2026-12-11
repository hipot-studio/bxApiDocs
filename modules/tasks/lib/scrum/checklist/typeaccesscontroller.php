<?php
namespace Bitrix\Tasks\Scrum\Checklist;

use Bitrix\Main\Access\AccessibleItem;
use Bitrix\Main\Access\BaseAccessController;
use Bitrix\Main\Access\User\AccessibleUser;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\CheckList\CheckListFacade;
use Bitrix\Tasks\Scrum\Service\DefinitionOfDoneService;
use Bitrix\Tasks\Scrum\Service\EntityService;
use Bitrix\Tasks\Scrum\Service\TypeService;

class TypeAccessController extends BaseAccessController
{
	public static function can($userId, string $action, $itemId = null, $params = null): bool
	{
		if (self::isTrustedAction($action))
		{
			return true;
		}

		$type = (new TypeService())->getType((int)$itemId);
		if ($type->isEmpty())
		{
			return false;
		}

		$groupId = (new EntityService())->getEntityById($type->getEntityId())->getGroupId();
		if ($groupId <= 0)
		{
			return false;
		}

		return (new DefinitionOfDoneService((int)$userId))->canEditSettings($groupId);
	}

	/**
	 * System operations of the definition of done mark the facade with the action they perform,
	 * and only that action is let through without the rights of the user.
	 */
	private static function isTrustedAction(string $action): bool
	{
		$currentAction = TypeChecklistFacade::$currentAccessAction;

		if ($currentAction === CheckListFacade::ACTION_ADD)
		{
			return $action === ActionDictionary::ACTION_CHECKLIST_ADD;
		}

		if ($currentAction === CheckListFacade::ACTION_REMOVE)
		{
			return $action === ActionDictionary::ACTION_CHECKLIST_EDIT;
		}

		return false;
	}

	protected function loadItem(int $itemId = null): ?AccessibleItem
	{
		return TypeModel::createFromId($itemId);
	}

	protected function loadUser(int $userId): AccessibleUser
	{
		return UserModel::createFromId($userId);
	}
}