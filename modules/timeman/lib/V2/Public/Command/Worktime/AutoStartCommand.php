<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Command\Worktime;

use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Timeman\V2\Internal\DI\Container;

/**
 * Starts the user's work day by the auto start, once per period of the target: from a browser, within the window
 * of the period, on a working day and while no day of the period is opened or closed. Only this command marks
 * a start as the auto start.
 *
 * On success the data is ['recordId' => int, 'startedAt' => int, 'periodKey' => string]; a refusal or a failure
 * carries a single error with one of the ERROR_* codes.
 */
class AutoStartCommand extends AbstractCommand
{
	/** Another run holds the auto start of the user right now. */
	public const ERROR_BUSY = 'TIMEMAN_AUTO_START_BUSY';
	public const ERROR_OUT_OF_WINDOW = 'TIMEMAN_AUTO_START_OUT_OF_WINDOW';
	public const ERROR_NOT_WORKING_DAY = 'TIMEMAN_AUTO_START_NOT_WORKING_DAY';
	public const ERROR_DEVICE_NOT_ALLOWED = 'TIMEMAN_AUTO_START_DEVICE_NOT_ALLOWED';
	/** The day of the period is opened, paused, closed, left unclosed or already auto started. */
	public const ERROR_DAY_STATE = 'TIMEMAN_AUTO_START_DAY_STATE';
	/** The start of the day did not succeed; the message is the one of the start. */
	public const ERROR_FAILED = 'TIMEMAN_AUTO_START_FAILED';

	/**
	 * @param int|null $now UTC moment the target is resolved at, now by default; the day starts at the real now
	 */
	public function __construct(
		#[PositiveNumber]
		public readonly int $userId,
		public readonly ?int $now = null,
	)
	{
	}

	protected function execute(): Result
	{
		$result = new Result();

		/** @var AutoStartCommandHandler $handler */
		$handler = Container::getInstance()->get(AutoStartCommandHandler::class);

		try
		{
			return $handler($this);
		}
		catch (\Exception $e)
		{
			return $result->addError(new Error($e->getMessage(), self::ERROR_FAILED));
		}
	}
}
