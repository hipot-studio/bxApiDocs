<?php

namespace Bitrix\BIConnector\Access\Rule;

use Bitrix\BIConnector\Access\Service\SourceAccessService;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\Main\Access\AccessibleItem;

/**
 * Rule of the general right to add external data. With the source axis off it answers as the right of
 * the analyst workspace did.
 */
final class ExternalDataAddRule extends BaseRule
{
	public function execute(?AccessibleItem $item = null, $params = null): bool
	{
		if (!Feature::isExternalEntitiesEnabled())
		{
			return false;
		}

		return SourceAccessService::getInstance()->canAddExternalData($this->user->getUserId());
	}
}
