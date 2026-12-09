<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Task\Reminder;

use Bitrix\Main\Error;
use Bitrix\Main\Validation\ValidationResult;
use Bitrix\Main\Validation\Validator\MinValidator;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder;
use Bitrix\Tasks\V2\Internal\Exception\Task\ReminderException;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Internal\Service\Reminder\ReminderError;
use Bitrix\Tasks\V2\Public\Command\AbstractCommand;
use Exception;

class UpdateReminderCommand extends AbstractCommand
{
	public function __construct(
		public readonly ?Reminder $reminder = null,
		public readonly ?int $id = null,
		public readonly ?int $taskId = null,
		public readonly ?int $userId = null,
		public readonly ?ReminderSeriesPatch $seriesPatch = null,
		public readonly ?ReminderOccurrencePatch $occurrencePatch = null,
		public readonly ?int $expectedSeriesVersion = null,
		public readonly bool $confirmClearFutureExceptions = false,
	)
	{
	}

	public function getId(): int
	{
		return $this->id ?? (int)$this->reminder?->getId();
	}

	protected function validateInternal(): ValidationResult
	{
		$validationResult = new ValidationResult();
		$hasCompositePatch = $this->seriesPatch !== null || $this->occurrencePatch !== null;
		if (($this->reminder === null) === !$hasCompositePatch)
		{
			return $validationResult->addError(
				ReminderError::createForUpdate(ReminderError::INVALID_RULE, 'seriesPatch'),
			);
		}
		$idValidation = (new MinValidator(min: 1))->validate($this->getId());
		if (!$idValidation->isSuccess())
		{
			return $idValidation;
		}
		if ($hasCompositePatch)
		{
			if ($this->taskId === null || $this->taskId <= 0)
			{
				return $validationResult->addError(
					ReminderError::createForUpdate(ReminderError::TASK_NOT_FOUND, 'taskId'),
				);
			}
			if ($this->expectedSeriesVersion === null)
			{
				return $validationResult->addError(
					ReminderError::createForUpdate(
						ReminderError::SERIES_VERSION_REQUIRED,
						'expectedSeriesVersion',
					),
				);
			}

			return $validationResult;
		}

		$current = Container::getInstance()->getReminderReadRepository()->getById($this->getId());
		if ($current === null)
		{
			return $validationResult->addError(
				ReminderError::createForUpdate(ReminderError::TASK_NOT_FOUND, 'id'),
			);
		}

		if ($current->compatibilityMode === 'legacyReadOnly')
		{
			return $validationResult->addError(
				ReminderError::createForUpdate(ReminderError::LEGACY_RECURRING_UNSUPPORTED),
			);
		}

		if ($current->recurrence !== null && $this->reminder !== null)
		{
			return $validationResult->addError(
				ReminderError::createForUpdate(ReminderError::INVALID_RULE, 'reminder'),
			);
		}
		if ($current->recurrence !== null && $this->expectedSeriesVersion === null)
		{
			return $validationResult->addError(
				ReminderError::createForUpdate(ReminderError::SERIES_CHANGED, 'expectedSeriesVersion'),
			);
		}
		if ($this->reminder?->recipients === [])
		{
			return $validationResult->addError(
				ReminderError::createForUpdate(ReminderError::RECIPIENTS_REQUIRED, 'reminder.recipients'),
			);
		}

		if (
			$this->reminder?->recipients === null
			&& count($current->recipients ?? []) > 1
			&& $this->reminder?->recipient !== null
			&& $this->reminder->recipient !== $current->recipient
		)
		{
			return $validationResult->addError(
				ReminderError::createForUpdate(ReminderError::RECIPIENTS_CONFLICT, 'reminder.recipient'),
			);
		}

		$props = array_filter(
			$this->reminder?->toArray() ?? [],
			static fn (mixed $value): bool => $value !== null,
		);
		$reminder = $current->cloneWith($props);

		$validationResult = Container::getInstance()->getValidationService()->validate($reminder);
		if (!$validationResult->isSuccess())
		{
			return $validationResult;
		}

		return $validationResult;
	}

	protected function executeInternal(): Result
	{
		$result = new Result();

		$handler = Container::getInstance()->get(UpdateReminderHandler::class);

		try
		{
			$reminder = $handler($this);

			return $result->setObject($reminder);
		}
		catch (Exception $e)
		{
			if ($e instanceof ReminderException && $e->getReminderErrorCode() !== null)
			{
				return $result->addError(ReminderError::createForUpdate(
					$e->getReminderErrorCode(),
					$e->getField(),
					reason: $e->getReason(),
				));
			}

			return $result->addError(Error::createFromThrowable($e));
		}
	}
}
