<?php

namespace Bitrix\BIConnector\Access\Rule;

use Bitrix\BIConnector\Access\Service\SourceAccessService;
use Bitrix\Main\Access\AccessibleItem;

/**
 * Per source rule: the source id comes as $params['sourceId'] or as the id of the item.
 */
final class SourceManageRule extends BaseRule
{
	public function execute(?AccessibleItem $item = null, $params = null): bool
	{
		$sourceId = (int)($params['sourceId'] ?? $item?->getId() ?? 0);

		return SourceAccessService::getInstance()->canManage($sourceId, $this->user->getUserId());
	}
}
