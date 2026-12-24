<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Repository;

use Bitrix\AiAssistant\Trigger\Enum\RestartStatusEnum;
use Bitrix\AiAssistant\Trigger\Model\RestartTriggerTable;
use Bitrix\AiAssistant\Trigger\Service\Dto\TriggerInitDto;
use Bitrix\Main\Type\DateTime;

class RestartRepository
{
	/**
	 * @throws \Exception
	 */
	public function update(TriggerInitDto $triggerInitDto, int $dateTimestamp, RestartStatusEnum $statusEnum): void
	{
		$dateRestart = $triggerInitDto->getTimeForRestartTrigger($dateTimestamp);

		if ($dateRestart === null)
		{
			$dateRestart = new DateTime();
			$statusEnum = RestartStatusEnum::Rejected;
		}

		$date = DateTime::createFromTimestamp($dateTimestamp);
		$insertFields = [
			'TRIGGER_ID' => $triggerInitDto->triggerId,
			'USER_ID' => $triggerInitDto->userId,
			'FIRST_START' => $date,
			'LAST_UPDATE' => $date,
			'NEXT_START' => $dateRestart,
			'STATUS' => $statusEnum->value,
		];

		$updateFields = [
			'LAST_UPDATE' => $date,
			'NEXT_START' => $dateRestart,
			'STATUS' => $statusEnum->value,
		];

		$uniqueFields = [
			'USER_ID',
			'TRIGGER_ID',
		];

		RestartTriggerTable::merge($insertFields, $updateFields, $uniqueFields);
	}

	public function rejectTrigger(int $userId, int $triggerId): void
	{
		$date = new DateTime();
		$insertFields = [
			'TRIGGER_ID' => $triggerId,
			'USER_ID' => $userId,
			'FIRST_START' => $date,
			'LAST_UPDATE' => $date,
			'NEXT_START' => $date,
			'STATUS' => RestartStatusEnum::Rejected,
		];

		$updateFields = [
			'LAST_UPDATE' => $date,
			'NEXT_START' => $date,
			'STATUS' => RestartStatusEnum::Rejected,
		];

		$uniqueFields = [
			'USER_ID',
			'TRIGGER_ID',
		];

		RestartTriggerTable::merge($insertFields, $updateFields, $uniqueFields);
	}
}
