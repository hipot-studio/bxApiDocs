<?php

namespace Bitrix\Tasks\Access\Permission;

use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\TemplateAccessController;
use Bitrix\Tasks\V2\Internal\DI\Container;

/**
 * Whether the user may replace the access list of a stored template with the one they sent.
 *
 * The interface sends the stored list back on every save, so an unchanged list is not an attempt
 * to change access and needs no right. The tariff is asked first: with the feature off nothing
 * would be written anyway, and a refusal there would only invent an error.
 */
class TemplateRightsChangeGuard
{
	public static function isChangeAllowed(
		int $userId,
		int $templateId,
		array $permissions,
		bool &$isChangeRequired = false,
	): bool
	{
		$isChangeRequired = false;

		if ($templateId <= 0)
		{
			return true;
		}

		if (!Container::getInstance()->getTariffService()->canManageTemplatePermissions())
		{
			return true;
		}

		if (TemplatePermissionSet::isSameAsStored($permissions, $templateId))
		{
			return true;
		}

		$isChangeRequired = true;

		return TemplateAccessController::can(
			$userId,
			ActionDictionary::ACTION_TEMPLATE_CHANGE_RIGHTS,
			$templateId,
		);
	}
}
