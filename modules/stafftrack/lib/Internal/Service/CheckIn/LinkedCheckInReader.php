<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\CheckIn;

use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Entity\CheckInType;
use Bitrix\StaffTrack\Internal\Model\CheckInTable;
use Bitrix\StaffTrack\Internal\Repository\CheckInRepository;

final class LinkedCheckInReader
{
	private static function matchesManualPoint(array $point, int $authorId, int $timestamp): bool
	{
		return (int)$point['USER_ID'] === $authorId
			&& (int)$point['ENTITY_TYPE'] === CheckInType::MANUAL->value
			&& $point['DATE_CREATE'] instanceof DateTime
			&& $point['DATE_CREATE']->getTimestamp() === $timestamp
		;
	}

	/** @return array{DESCRIPTION: ?string, FILE_IDS: int[]}|null */
	public function read(int $checkInId, int $authorId, int $timestamp): ?array
	{
		if ($checkInId <= 0 || $authorId <= 0 || $timestamp <= 0)
		{
			return null;
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);

		try
		{
			$point = CheckInTable::getByPrimary($checkInId, [
				'select' => ['USER_ID', 'ENTITY_TYPE', 'DATE_CREATE', 'DESCRIPTION', 'FILE_IDS'],
			])->fetch();

			if ($point !== false)
			{
				if (!self::matchesManualPoint($point, $authorId, $timestamp))
				{
					return null;
				}
			}
			else
			{
				$point = (new CheckInRepository())->findAggregatedManualCheckIn($authorId, $checkInId, $timestamp);
				if ($point === null)
				{
					return null;
				}
			}

			$fileIds = [];
			foreach ((array)($point['FILE_IDS'] ?? []) as $fileId)
			{
				if ((is_int($fileId) || is_string($fileId)) && (int)$fileId > 0)
				{
					$fileIds[] = (int)$fileId;
				}
			}

			$description = $point['DESCRIPTION'] ?? null;

			return [
				'DESCRIPTION' => is_string($description) ? $description : null,
				'FILE_IDS' => $fileIds,
			];
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}
}
