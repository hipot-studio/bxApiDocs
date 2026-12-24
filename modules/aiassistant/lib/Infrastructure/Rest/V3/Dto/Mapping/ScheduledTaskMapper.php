<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Infrastructure\Rest\V3\Dto\Mapping;

use Bitrix\AiAssistant\Infrastructure\Rest\V3\Dto\ScheduledTaskItemDto;
use Bitrix\AiAssistant\ScheduledTask\Enum\DeliveryMode;
use Bitrix\AiAssistant\ScheduledTask\Service\ScheduledTaskOutputFormatter;
use Bitrix\Main\Web\Json;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Dto\Mapping\Mapper;

final class ScheduledTaskMapper extends Mapper
{
	public function mapCollection(array $items, array $fields = []): DtoCollection
	{
		$collection = new DtoCollection(ScheduledTaskItemDto::class);
		foreach ($items as $item)
		{
			$dto = new ScheduledTaskItemDto();
			if ($this->isSelected('id', $fields))
			{
				$dto->id = isset($item['ID']) ? (int)$item['ID'] : null;
			}
			if ($this->isSelected('title', $fields))
			{
				$dto->title = isset($item['TITLE']) ? (string)$item['TITLE'] : null;
			}
			if ($this->isSelected('prompt', $fields))
			{
				$dto->prompt = isset($item['PROMPT']) ? (string)$item['PROMPT'] : null;
			}
			if ($this->isSelected('schedule', $fields))
			{
				$dto->schedule = $this->mapSchedule($item);
			}
			if ($this->isSelected('deliveryMode', $fields))
			{
				$dto->deliveryMode = DeliveryMode::from(
					(string)($item['DELIVERY_MODE'] ?? ''),
				)->value;
			}
			if ($this->isSelected('deliveryChatId', $fields))
			{
				$dto->deliveryChatId = isset($item['DELIVERY_CHAT_ID'])
					? (int)$item['DELIVERY_CHAT_ID']
					: null;
			}
			if ($this->isSelected('status', $fields))
			{
				$dto->status = isset($item['STATUS']) ? (string)$item['STATUS'] : null;
			}
			if ($this->isSelected('version', $fields))
			{
				$dto->version = isset($item['VERSION']) ? (int)$item['VERSION'] : null;
			}
			if ($this->isSelected('nextExecAt', $fields))
			{
				$dto->nextExecAt = ScheduledTaskOutputFormatter::formatUtc($item['NEXT_EXEC_AT'] ?? null);
			}
			if ($this->isSelected('createdAt', $fields))
			{
				$dto->createdAt = ScheduledTaskOutputFormatter::formatUtc($item['CREATED_AT'] ?? null);
			}
			if ($this->isSelected('updatedAt', $fields))
			{
				$dto->updatedAt = ScheduledTaskOutputFormatter::formatUtc($item['UPDATED_AT'] ?? null);
			}
			if ($this->isSelected('lastRun', $fields))
			{
				$dto->lastRun = $this->mapLastRun($item['LAST_RUN'] ?? null);
			}
			if ($this->isSelected('state', $fields))
			{
				$dto->state = ScheduledTaskOutputFormatter::decodeState($item['STATE'] ?? null);
			}
			if ($this->isSelected('lastSuccessAt', $fields))
			{
				$dto->lastSuccessAt = ScheduledTaskOutputFormatter::formatUtc($item['LAST_SUCCESS_AT'] ?? null);
			}
			$collection->add($dto);
		}

		return $collection;
	}

	private function isSelected(string $field, array $fields): bool
	{
		return $fields === [] || in_array($field, $fields, true);
	}

	private function mapSchedule(array $item): ?array
	{
		if (!isset($item['SCHEDULE_TYPE'], $item['SCHEDULE_DATA'], $item['TIMEZONE']))
		{
			return null;
		}

		$data = Json::decode((string)$item['SCHEDULE_DATA']);
		if (!is_array($data))
		{
			return null;
		}

		return [
			'type' => (string)$item['SCHEDULE_TYPE'],
			'timezone' => (string)$item['TIMEZONE'],
			...$data,
		];
	}

	private function mapLastRun(mixed $run): ?array
	{
		if (!is_array($run))
		{
			return null;
		}

		return [
			'id' => isset($run['ID']) ? (int)$run['ID'] : null,
			'status' => isset($run['STATUS']) ? (string)$run['STATUS'] : null,
			'scheduledAt' => ScheduledTaskOutputFormatter::formatUtc($run['SCHEDULED_AT'] ?? null),
			'startedAt' => ScheduledTaskOutputFormatter::formatUtc($run['STARTED_AT'] ?? null),
			'finishedAt' => ScheduledTaskOutputFormatter::formatUtc($run['FINISHED_AT'] ?? null),
			'errorCode' => isset($run['ERROR_CODE']) ? (string)$run['ERROR_CODE'] : null,
			'errorMessage' => isset($run['ERROR_MESSAGE']) ? (string)$run['ERROR_MESSAGE'] : null,
		];
	}
}
