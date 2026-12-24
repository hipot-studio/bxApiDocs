<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Service;

use Bitrix\AiAssistant\ScheduledTask\Dto\ScheduleSpec;
use Bitrix\AiAssistant\ScheduledTask\Enum\DeliveryMode;
use Bitrix\AiAssistant\ScheduledTask\Enum\TaskStatus;
use Bitrix\AiAssistant\ScheduledTask\Exception\ScheduledTaskValidationException;
use Bitrix\AiAssistant\ScheduledTask\Repository\ScheduledTaskRepository;
use Bitrix\Main\ORM\Data\AddResult;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;

final class ScheduledTaskService
{
	private const PROMPT_MAX_BYTES = 65535;

	private ScheduledTaskRepository $repository;
	private ScheduleCalculator $calculator;

	public function __construct(
		?ScheduledTaskRepository $repository = null,
		?ScheduleCalculator $calculator = null,
	)
	{
		$this->repository = $repository ?? new ScheduledTaskRepository();
		$this->calculator = $calculator ?? new ScheduleCalculator();
	}

	public function create(
		int $userId,
		string $title,
		string $prompt,
		ScheduleSpec $schedule,
		?DateTime $reference = null,
		?DeliveryMode $deliveryMode = null,
		?int $deliveryChatId = null,
	): AddResult
	{
		if ($userId < 1)
		{
			throw new \InvalidArgumentException('User ID must be positive');
		}

		$now = $reference ?? new DateTime();
		$fields = $this->buildScheduleFields($title, $prompt, $schedule, $now);
		$fields += $this->buildDeliveryFields($deliveryMode, $deliveryChatId);
		$fields += [
			'USER_ID' => $userId,
			'STATUS' => TaskStatus::Active->value,
			'VERSION' => 1,
			'CREATED_AT' => clone $now,
		];

		return $this->repository->create($fields);
	}

	public function update(
		int $taskId,
		int $expectedVersion,
		string $title,
		string $prompt,
		ScheduleSpec $schedule,
		?DateTime $reference = null,
		?DeliveryMode $deliveryMode = null,
		?int $deliveryChatId = null,
	): bool
	{
		if ($taskId < 1 || $expectedVersion < 1)
		{
			throw new \InvalidArgumentException('Task ID and version must be positive');
		}

		$fields = $this->buildScheduleFields(
			$title,
			$prompt,
			$schedule,
			$reference ?? new DateTime(),
		);
		$fields += $this->buildDeliveryFields($deliveryMode, $deliveryChatId);
		$fields['VERSION'] = $expectedVersion + 1;

		return $this->repository->updateIfVersion($taskId, $expectedVersion, $fields);
	}

	public function updateForUser(
		int $userId,
		int $taskId,
		int $expectedVersion,
		string $title,
		string $prompt,
		ScheduleSpec $schedule,
		?DateTime $reference = null,
		?DeliveryMode $deliveryMode = null,
		?int $deliveryChatId = null,
	): bool
	{
		if ($userId < 1 || $taskId < 1 || $expectedVersion < 1)
		{
			throw new \InvalidArgumentException('User ID, task ID and version must be positive');
		}

		$fields = $this->buildScheduleFields(
			$title,
			$prompt,
			$schedule,
			$reference ?? new DateTime(),
		);
		if ($deliveryMode !== null)
		{
			$fields += $this->buildDeliveryFields($deliveryMode, $deliveryChatId);
		}
		elseif ($deliveryChatId !== null)
		{
			throw new ScheduledTaskValidationException(
				field: 'deliveryMode',
				reason: 'required',
				expected: 'delivery mode when deliveryChatId is provided',
			);
		}
		$fields['VERSION'] = $expectedVersion + 1;

		return $this->repository->updateForUserIfVersionAndStatus(
			$taskId,
			$userId,
			$expectedVersion,
			[TaskStatus::Active, TaskStatus::Paused, TaskStatus::Failed],
			$fields,
		);
	}

	private function buildDeliveryFields(?DeliveryMode $deliveryMode, ?int $deliveryChatId): array
	{
		$deliveryMode ??= DeliveryMode::New;
		if ($deliveryMode->requiresChatId())
		{
			if ($deliveryChatId === null || $deliveryChatId < 1)
			{
				throw new ScheduledTaskValidationException(
					field: 'deliveryChatId',
					reason: 'required',
					expected: 'positive integer for origin or custom delivery',
				);
			}
		}
		elseif ($deliveryChatId !== null)
		{
			throw new ScheduledTaskValidationException(
				field: 'deliveryChatId',
				reason: 'incompatible_fields',
				conflictingFields: ['deliveryMode'],
			);
		}

		return [
			'DELIVERY_MODE' => $deliveryMode->value,
			'DELIVERY_CHAT_ID' => $deliveryChatId,
		];
	}

	private function buildScheduleFields(
		string $title,
		string $prompt,
		ScheduleSpec $schedule,
		DateTime $reference,
	): array
	{
		$title = trim($title);
		if ($title === '')
		{
			throw new ScheduledTaskValidationException(
				field: 'title',
				reason: 'required',
			);
		}
		if (mb_strlen($title) > 255)
		{
			throw new ScheduledTaskValidationException(
				field: 'title',
				reason: 'invalid_length',
				expected: 'at most 255 characters',
			);
		}

		if (trim($prompt) === '')
		{
			throw new ScheduledTaskValidationException(
				field: 'prompt',
				reason: 'required',
			);
		}
		if (strlen($prompt) > self::PROMPT_MAX_BYTES)
		{
			throw new ScheduledTaskValidationException(
				field: 'prompt',
				reason: 'invalid_length',
				expected: 'at most 65535 bytes in UTF-8',
			);
		}

		$nextExecution = $this->calculator->calculateNext($schedule, $reference);
		if ($nextExecution === null)
		{
			throw new ScheduledTaskValidationException(
				field: 'schedule',
				reason: 'no_future_execution',
			);
		}

		return [
			'TITLE' => $title,
			'PROMPT' => $prompt,
			'SCHEDULE_TYPE' => $schedule->type->value,
			'SCHEDULE_DATA' => Json::encode($schedule->toScheduleData()),
			'TIMEZONE' => $schedule->timezone,
			'NEXT_EXEC_AT' => $nextExecution,
			'UPDATED_AT' => clone $reference,
		];
	}
}
