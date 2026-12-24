<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\CheckIn;

use Bitrix\Main\Application;
use Bitrix\StaffTrack\Dictionary\Option;
use Bitrix\StaffTrack\Model\OptionTable;
use Bitrix\StaffTrack\Provider\OptionProvider;
use Bitrix\StaffTrack\Service\OptionService;

final class DialogSelectionWriter
{
	private const MAX_ATTEMPTS = 3;

	public function save(int $userId, ?array $dialogIds, ?int $checkInId = null): void
	{
		if ($dialogIds === null)
		{
			return;
		}

		$option = Option::LAST_SELECTED_DIALOG_ID;
		$codec = new DialogSelectionCodec();
		$service = OptionService::getInstance();
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++)
			{
				$row = OptionTable::getRow([
					'select' => ['VALUE'],
					'filter' => ['=USER_ID' => $userId, '=NAME' => $option->value],
				]);
				$stored = $row === null ? null : (string)$row['VALUE'];
				$storedCheckInId = $codec->getCheckInId($stored);
				if ($checkInId !== null && $storedCheckInId !== null && $checkInId <= $storedCheckInId)
				{
					return;
				}

				$value = $codec->encode($dialogIds, $checkInId ?? $storedCheckInId);
				if ($value === $stored)
				{
					return;
				}

				$saved = $stored === null
					? $service->insertIfAbsent($userId, $option, $value)
					: $service->replaceIfEquals($userId, $option, $stored, $value)
				;
				if ($saved)
				{
					OptionProvider::getInstance()->invalidateCache($userId);

					return;
				}
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}

		throw new \RuntimeException('Cannot save the current check-in dialog selection');
	}
}
