<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Service\AnnualSummary;

use Bitrix\Intranet\Internal\Config\Feature\AnnualSummaryFlag;
use Bitrix\Intranet\Repository\UserRepository;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\FeatureFlagTable;
use Bitrix\Main\Config\Option;
use Bitrix\Main\ObjectNotFoundException;
use Bitrix\Main\SystemException;

final class ShowControl
{
	public function resetUserShow(int $userId): void
	{
		(new AdminAccess())->assertAllowed();
		if ($userId <= 0 || $userId > 2147483647)
		{
			throw new ArgumentException('User ID must be a positive int32.', 'userId');
		}

		if ((new UserRepository())->getUserById($userId) === null)
		{
			throw new ObjectNotFoundException('User is unavailable.');
		}

		if (!\CUserOptions::DeleteOption('intranet', 'annual_summary_last_show', false, $userId))
		{
			throw new SystemException('Failed to reset annual summary display.');
		}
	}

	public function showNow(): void
	{
		(new AdminAccess())->assertAllowed();
		$now = time();
		Feature::enable(AnnualSummaryFlag::class);
		$enabled = FeatureFlagTable::query()
			->setSelect(['ENABLED'])
			->where('CODE', AnnualSummaryFlag::class)
			->fetchObject()
			?->getEnabled()
		;
		if ($enabled !== true)
		{
			throw new SystemException('Failed to enable annual summary.');
		}

		Option::set('intranet', 'annual_summary_start_show', (string)$now, '');
	}
}
