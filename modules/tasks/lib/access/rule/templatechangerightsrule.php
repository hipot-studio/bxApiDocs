<?php

namespace Bitrix\Tasks\Access\Rule;

use Bitrix\Main\Access\AccessibleItem;
use Bitrix\Main\Access\Rule\AbstractRule;
use Bitrix\Tasks\Access\Model\TemplateModel;
use Bitrix\Tasks\Access\Permission\PermissionDictionary;
use Bitrix\Tasks\Access\TemplateAccessController;

/**
 * Right to change the access list of a template. It is not the right to edit the template itself:
 * a role permission to edit other people's templates says nothing about who may hand out access to them.
 *
 * @property TemplateAccessController $controller
 */
class TemplateChangeRightsRule extends AbstractRule
{
	public function execute(AccessibleItem $item = null, $params = null): bool
	{
		if (!$item instanceof TemplateModel)
		{
			$this->controller->addError(static::class, 'Incorrect template');

			return false;
		}

		if ($this->user->isAdmin())
		{
			return true;
		}

		if (!$item->getId())
		{
			$this->controller->addError(static::class, 'Access to template rights denied');

			return false;
		}

		if ($item->getTemplatePermission($this->user, PermissionDictionary::TEMPLATE_FULL))
		{
			return true;
		}

		$createdBy = $item->getCreatedBy();
		if ($createdBy > 0 && $createdBy === $this->user->getUserId())
		{
			return true;
		}

		$this->controller->addError(static::class, 'Access to template rights denied');

		return false;
	}
}
