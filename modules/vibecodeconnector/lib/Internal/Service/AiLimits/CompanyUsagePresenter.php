<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Vibecodeconnector\Public\Dto\AiLimits\CompanyUsage;

final class CompanyUsagePresenter
{
	public function toArray(CompanyUsage $usage): array
	{
		$data = $usage->toArray();
		foreach ($data['groups'] as &$group)
		{
			$group['title'] = UsageGroup::resolveTitle($group['id'], $group['title'] ?? null);
		}
		unset($group);

		return $data;
	}
}
