<?php

namespace Bitrix\BIConnector\Access\Rule;

use Bitrix\BIConnector\Access\Service\SourceAccessService;
use Bitrix\Main\Access\AccessibleItem;

/**
 * Rule of the right to configure the access to the sources. The right to configure the rights of the
 * module covers it, the same way it covers the table rights.
 */
final class SettingsEditSourceRightsRule extends BaseRule
{
	public function execute(?AccessibleItem $item = null, $params = null): bool
	{
		return SourceAccessService::getInstance()->canEditSourceRights($this->user->getUserId());
	}
}
