<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Task\Reminder;

use Bitrix\Main\Error;
use Bitrix\Main\Validation\Rule\Recursive\Validatable;
use Bitrix\Main\Validation\ValidationResult;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder;
use Bitrix\Tasks\V2\Internal\Entity\Task\ReminderCollection;
use Bitrix\Tasks\V2\Internal\Exception\Task\ReminderException;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Internal\Service\Reminder\ReminderError;
use Bitrix\Tasks\V2\Internal\Service\Reminder\ReminderStoredIntervalValidator;
use Bitrix\Tasks\V2\Public\Command\AbstractCommand;
use Exception;

class AddReminderCommand extends AbstractCommand
{
	public function __construct(
		#[Validatable]
		public readonly Reminder $reminder,
	)
	{
	}

	protected function validateInternal(): ValidationResult
	{
		$result = parent::validateInternal();
		if (!$result->isSuccess())
		{
			return $result;
		}

		if ($this->reminder->recurrence !== null && $this->reminder->rrule !== null)
		{
			return $result->addError(
				ReminderError::create(ReminderError::INVALID_RULE, 'reminder.rrule'),
			);
		}

		if ($this->reminder->recipients === [] || (
			$this->reminder->recipients === null
			&& $this->reminder->recipient === null
		))
		{
			return $result->addError(
				ReminderError::create(ReminderError::RECIPIENTS_REQUIRED, 'reminder.recipients'),
			);
		}

		return ReminderStoredIntervalValidator::validate(
			new ReminderCollection($this->reminder),
			$result,
			Container::getInstance()->getReminderReadRepository(),
		);
	}

	protected function executeInternal(): Result
	{
		$result = new Result();

		$handler = Container::getInstance()->get(AddReminderHandler::class);

		try
		{
			$reminder = $handler($this);
		}
		catch (Exception $e)
		{
			if ($e instanceof ReminderException && $e->getReminderErrorCode() !== null)
			{
				return $result->addError(ReminderError::create($e->getReminderErrorCode(), $e->getField()));
			}

			return $result->addError(Error::createFromThrowable($e));
		}

		return $result->setObject($reminder);
	}
}
