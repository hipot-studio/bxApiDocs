<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Infrastructure\Rest\V3\Controller;

use Bitrix\AiAssistant\Infrastructure\Rest\V3\Dto\ScheduledTaskItemDto;
use Bitrix\AiAssistant\Infrastructure\Rest\V3\Exception\ScheduledTaskConflictRestException;
use Bitrix\AiAssistant\Infrastructure\Rest\V3\Exception\ScheduledTaskEmptyUpdateRestException;
use Bitrix\AiAssistant\Infrastructure\Rest\V3\Exception\ScheduledTaskLimitRestException;
use Bitrix\AiAssistant\Infrastructure\Rest\V3\Exception\ScheduledTaskStateRestException;
use Bitrix\AiAssistant\Infrastructure\Rest\V3\Exception\ScheduledTaskValidationRestException;
use Bitrix\AiAssistant\Infrastructure\Rest\V3\Query\ScheduledTaskQueryService;
use Bitrix\AiAssistant\Infrastructure\Rest\V3\Request\ScheduledTaskVersionRequest;
use Bitrix\AiAssistant\Infrastructure\Rest\V3\Request\UpdateScheduledTaskRequest;
use Bitrix\AiAssistant\ScheduledTask\Dto\ScheduleSpec;
use Bitrix\AiAssistant\ScheduledTask\Enum\DeliveryMode;
use Bitrix\AiAssistant\ScheduledTask\Enum\ScheduleType;
use Bitrix\AiAssistant\ScheduledTask\Exception\InvalidScheduledTaskTransitionException;
use Bitrix\AiAssistant\ScheduledTask\Exception\ScheduledTaskConflictException;
use Bitrix\AiAssistant\ScheduledTask\Exception\ScheduledTaskLimitExceededException;
use Bitrix\AiAssistant\ScheduledTask\Exception\ScheduledTaskNotFoundException;
use Bitrix\AiAssistant\ScheduledTask\Exception\ScheduledTaskSubscriptionRequiredException;
use Bitrix\AiAssistant\ScheduledTask\Exception\ScheduledTaskValidationException;
use Bitrix\AiAssistant\ScheduledTask\Repository\ScheduledTaskRunRepository;
use Bitrix\AiAssistant\ScheduledTask\Service\ScheduledTaskManagementService;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Web\Json;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\RequiredGroup;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Exception\EntityNotFoundException;
use Bitrix\Rest\V3\Exception\MarketSubscriptionRequiredException;
use Bitrix\Rest\V3\Interaction\Request\AddRequest;
use Bitrix\Rest\V3\Interaction\Request\GetRequest;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Interaction\Response\DeleteResponse;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;

#[DtoType(ScheduledTaskItemDto::class)]
final class ScheduledTask extends RestController
{
	public function listAction(ListRequest $request): ListResponse
	{
		return new ListResponse(
			(new ScheduledTaskQueryService())->list($this->getCurrentUserId(), $request),
		);
	}

	public function getAction(GetRequest $request): GetResponse
	{
		$id = (int)$request->id;
		$task = (new ScheduledTaskManagementService())->get($this->getCurrentUserId(), $id);
		if ($task === null)
		{
			throw new EntityNotFoundException($id);
		}

		$fields = $request->select?->getList() ?? [];
		if ($fields === [] || in_array('lastRun', $fields, true))
		{
			$latestRuns = (new ScheduledTaskRunRepository())->findLatestByTaskIds([$id]);
			$task['LAST_RUN'] = $latestRuns[$id] ?? null;
		}

		return new GetResponse(
			$this->getDtoMapper()->mapOne($task, $fields),
		);
	}

	public function addAction(AddRequest $request): GetResponse
	{
		/** @var ScheduledTaskItemDto $dto */
		$dto = $request->fields->convertToDto(RequiredGroup::Add->value);
		$task = $this->runManagementOperation(
			fn() => (new ScheduledTaskManagementService())->create(
				$this->getCurrentUserId(),
				(string)$dto->title,
				(string)$dto->prompt,
				$this->buildScheduleSpec($dto->schedule),
				isset($dto->deliveryMode) ? $this->parseDeliveryMode((string)$dto->deliveryMode) : null,
				isset($dto->deliveryChatId) ? (int)$dto->deliveryChatId : null,
			),
		);

		return new GetResponse($this->getDtoMapper()->mapOne($task));
	}

	public function updateAction(UpdateScheduledTaskRequest $request): GetResponse
	{
		$id = $request->id;
		$items = $request->fields->getItems();
		if ($items === [])
		{
			throw new ScheduledTaskEmptyUpdateRestException();
		}

		$managementService = new ScheduledTaskManagementService();
		$current = $managementService->get($this->getCurrentUserId(), $id);
		if ($current === null)
		{
			throw new EntityNotFoundException($id);
		}

		/** @var ScheduledTaskItemDto $dto */
		$dto = $request->fields->convertToDto(RequiredGroup::Update->value);
		$task = $this->runManagementOperation(
			function () use ($current, $dto, $id, $items, $managementService, $request): array
			{
				$title = array_key_exists('title', $items) ? (string)$dto->title : (string)$current['TITLE'];
				$prompt = array_key_exists('prompt', $items) ? (string)$dto->prompt : (string)$current['PROMPT'];
				$schedule = array_key_exists('schedule', $items)
					? $this->buildScheduleSpec($dto->schedule)
					: $this->buildScheduleSpecFromTask($current);

				$deliveryMode = null;
				$deliveryChatId = null;
				if (array_key_exists('deliveryMode', $items) || array_key_exists('deliveryChatId', $items))
				{
					$currentDeliveryMode = DeliveryMode::from((string)$current['DELIVERY_MODE']);
					$deliveryMode = array_key_exists('deliveryMode', $items)
						? $this->parseDeliveryMode((string)$dto->deliveryMode)
						: $currentDeliveryMode;
					if (array_key_exists('deliveryChatId', $items))
					{
						$deliveryChatId = $dto->deliveryChatId;
					}
					elseif ($deliveryMode !== $currentDeliveryMode)
					{
						$deliveryChatId = null;
					}
					elseif (!$deliveryMode->requiresChatId())
					{
						$deliveryMode = null;
					}
					else
					{
						$deliveryChatId = isset($current['DELIVERY_CHAT_ID'])
							? (int)$current['DELIVERY_CHAT_ID']
							: null;
					}
				}

				return $managementService->update(
					$this->getCurrentUserId(),
					$id,
					$request->expectedVersion,
					$title,
					$prompt,
					$schedule,
					$deliveryMode,
					$deliveryChatId,
				);
			},
			$id,
		);

		return new GetResponse($this->getDtoMapper()->mapOne($task));
	}

	public function pauseAction(ScheduledTaskVersionRequest $request): GetResponse
	{
		$task = $this->runManagementOperation(
			fn() => (new ScheduledTaskManagementService())->pause(
				$this->getCurrentUserId(),
				$request->id,
				$request->expectedVersion,
			),
			$request->id,
		);

		return new GetResponse($this->getDtoMapper()->mapOne($task));
	}

	public function resumeAction(ScheduledTaskVersionRequest $request): GetResponse
	{
		$task = $this->runManagementOperation(
			fn() => (new ScheduledTaskManagementService())->resume(
				$this->getCurrentUserId(),
				$request->id,
				$request->expectedVersion,
			),
			$request->id,
		);

		return new GetResponse($this->getDtoMapper()->mapOne($task));
	}

	public function deleteAction(ScheduledTaskVersionRequest $request): DeleteResponse
	{
		$result = $this->runManagementOperation(
			fn() => (new ScheduledTaskManagementService())->delete(
				$this->getCurrentUserId(),
				$request->id,
				$request->expectedVersion,
			),
			$request->id,
		);

		return new DeleteResponse($result);
	}

	private function getCurrentUserId(): int
	{
		return (int)CurrentUser::get()->getId();
	}

	private function buildScheduleSpec(array $schedule): ScheduleSpec
	{
		return new ScheduleSpec(
			type: $this->parseScheduleType((string)($schedule['type'] ?? '')),
			timezone: (string)($schedule['timezone'] ?? ''),
			localAt: isset($schedule['localAt']) ? (string)$schedule['localAt'] : null,
			time: isset($schedule['time']) ? (string)$schedule['time'] : null,
			weekdays: isset($schedule['weekdays']) && is_array($schedule['weekdays'])
				? $schedule['weekdays']
				: [],
			day: $this->parseScheduleDay($schedule),
		);
	}

	private function parseScheduleDay(array $schedule): ?int
	{
		if (!isset($schedule['day']))
		{
			return null;
		}
		if (!is_int($schedule['day']))
		{
			throw new ScheduledTaskValidationException(
				field: 'schedule.day',
				reason: 'invalid_value',
				expected: 'integer from 1 to 31',
			);
		}

		return $schedule['day'];
	}

	private function parseScheduleType(string $value): ScheduleType
	{
		try
		{
			return ScheduleType::from($value);
		}
		catch (\ValueError)
		{
			throw new ScheduledTaskValidationException(
				field: 'schedule.type',
				reason: 'invalid_value',
				allowedValues: array_map(
					static fn(ScheduleType $type): string => $type->value,
					ScheduleType::cases(),
				),
			);
		}
	}

	private function parseDeliveryMode(string $value): DeliveryMode
	{
		try
		{
			return DeliveryMode::from($value);
		}
		catch (\ValueError)
		{
			throw new ScheduledTaskValidationException(
				field: 'deliveryMode',
				reason: 'invalid_value',
				allowedValues: array_map(
					static fn(DeliveryMode $mode): string => $mode->value,
					DeliveryMode::cases(),
				),
			);
		}
	}

	private function buildScheduleSpecFromTask(array $task): ScheduleSpec
	{
		$data = Json::decode((string)$task['SCHEDULE_DATA']);
		if (!is_array($data))
		{
			throw new \InvalidArgumentException('Schedule data must be a JSON object');
		}

		return $this->buildScheduleSpec([
			'type' => (string)$task['SCHEDULE_TYPE'],
			'timezone' => (string)$task['TIMEZONE'],
			...$data,
		]);
	}

	private function runManagementOperation(callable $operation, int $taskId = 0): mixed
	{
		try
		{
			return $operation();
		}
		catch (ScheduledTaskNotFoundException)
		{
			throw new EntityNotFoundException($taskId);
		}
		catch (ScheduledTaskConflictException)
		{
			throw new ScheduledTaskConflictRestException();
		}
		catch (ScheduledTaskLimitExceededException)
		{
			throw new ScheduledTaskLimitRestException();
		}
		catch (ScheduledTaskSubscriptionRequiredException)
		{
			throw new MarketSubscriptionRequiredException();
		}
		catch (InvalidScheduledTaskTransitionException)
		{
			throw new ScheduledTaskStateRestException();
		}
		catch (ScheduledTaskValidationException $exception)
		{
			throw new ScheduledTaskValidationRestException($exception);
		}
	}
}
