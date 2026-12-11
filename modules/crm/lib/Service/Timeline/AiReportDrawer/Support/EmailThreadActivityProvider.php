<?php

namespace Bitrix\Crm\Service\Timeline\AiReportDrawer\Support;

use Bitrix\Crm\Activity\Email\Read\ThreadProvider;
use Bitrix\Crm\Activity\Provider\Email;
use Bitrix\Crm\ActivityTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;

final class EmailThreadActivityProvider
{
	public function getByActivityId(int $activityId, int $ownerTypeId, int $ownerId): array
	{
		if ($activityId <= 0 || $ownerTypeId <= 0 || $ownerId <= 0)
		{
			return [];
		}

		$activity = ActivityTable::query()
			->setSelect(['THREAD_ID'])
			->where('ID', $activityId)
			->where('PROVIDER_ID', Email::getId())
			->fetch()
		;
		$threadId = (int)($activity['THREAD_ID'] ?? 0);
		if ($threadId <= 0)
		{
			return [];
		}

		$letters = ActivityTable::query()
			->setSelect(['ID', 'TYPE_ID', 'PROVIDER_ID', 'START_TIME', 'SETTINGS'])
			->where('THREAD_ID', $threadId)
			->where('BINDINGS.OWNER_TYPE_ID', $ownerTypeId)
			->where('BINDINGS.OWNER_ID', $ownerId)
			->where('PROVIDER_ID', Email::getId())
			->setOrder(['START_TIME' => 'ASC', 'ID' => 'ASC'])
			->setLimit(ThreadProvider::MAX_THREAD)
			->fetchAll()
		;

		// The parties of a letter closed to the reader are none of his.
		$closedIds = FormActivityConcealment::forHitReader((int)Container::getInstance()->getContext()->getUserId())
			->closedLetterIdsAmong($letters)
		;

		return array_values(array_filter(
			$letters,
			static fn (array $letter): bool => !isset($closedIds[(int)$letter['ID']]),
		));
	}
}
