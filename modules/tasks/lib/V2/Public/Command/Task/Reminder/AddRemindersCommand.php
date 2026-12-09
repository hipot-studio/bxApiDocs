<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Task\Reminder;

use Bitrix\Main\Error;
use Bitrix\Main\Validation\ValidationResult;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Entity\Task\ReminderCollection;
use Bitrix\Tasks\V2\Internal\Exception\Task\ReminderException;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Internal\Service\Reminder\ReminderBatchValidator;
use Bitrix\Tasks\V2\Internal\Service\Reminder\ReminderError;
use Bitrix\Tasks\V2\Internal\Service\Reminder\ReminderStoredIntervalValidator;
use Bitrix\Tasks\V2\Public\Command\AbstractCommand;
use Exception;

final class AddRemindersCommand extends AbstractCommand
{
	public function __construct(
		public readonly ReminderCollection $reminders,
	)
	{
	}

	protected function validateInternal(): ValidationResult
	{
		$result = Container::getInstance()->getValidationService()->validate($this->reminders);
		if ($this->reminders->isEmpty())
		{
			return $result->addError(ReminderError::create(ReminderError::INVALID_RULE, 'reminders'));
		}

		ReminderBatchValidator::validate($this->reminders, $result);
		if (!$result->isSuccess())
		{
			return $result;
		}

		return ReminderStoredIntervalValidator::validate(
			$this->reminders,
			$result,
			Container::getInstance()->getReminderReadRepository(),
		);
	}

	protected function executeInternal(): Result
	{
		$result = new Result();
		$handler = Container::getInstance()->get(AddRemindersHandler::class);

		try
		{
			return $result->setCollection($handler($this));
		}
		catch (Exception $exception)
		{
			if ($exception instanceof ReminderException && $exception->getReminderErrorCode() !== null)
			{
				return $result->addError(
					ReminderError::create($exception->getReminderErrorCode(), $exception->getField()),
				);
			}

			return $result->addError(Error::createFromThrowable($exception));
		}
	}
}
