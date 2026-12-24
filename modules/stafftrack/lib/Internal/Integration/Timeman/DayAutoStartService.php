<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Timeman;

use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\Timeman\Integration\Intranet\Settings;
use Bitrix\Timeman\Service\DependencyManager;
use Bitrix\Timeman\V2\Public\Command\Worktime\AutoStartCommand;
use Bitrix\Timeman\V2\Public\Dto\AutoStart\AutoStartTarget;
use Bitrix\Timeman\V2\Public\Provider\AutoStartProvider;

/**
 * The automatic start of the work day as work time tracking gives it to the module: the target of the start and the
 * start itself. Work time tracking is updated apart from the module, and the one before the automatic start has none
 * of it: there is nothing to aim at and nothing to start then.
 *
 * Work time tracking starts the day of whoever it is asked to; who may have it started is asked here, before the start,
 * the way its own actions ask it.
 */
class DayAutoStartService
{
	/** Another request is starting the day of the employee right now. */
	public const REFUSAL_BUSY = 'busy';
	public const REFUSAL_OUT_OF_WINDOW = 'out_of_window';
	public const REFUSAL_NOT_WORKING_DAY = 'not_working_day';
	public const REFUSAL_DEVICE_NOT_ALLOWED = 'device_not_allowed';
	/** The day of the period is opened, paused, closed, left unclosed or already started automatically. */
	public const REFUSAL_DAY_STATE = 'day_state';
	/** The day is not started for any other reason, work time tracking without the automatic start among them. */
	public const REFUSAL_FAILED = 'failed';

	/**
	 * The provider of the target came with the event before the start and the context of its place: one class answers
	 * for the whole interface of work time tracking the start of the day from the office stands on.
	 */
	public function isApiAvailable(): bool
	{
		return Loader::includeModule('timeman')
			&& class_exists(AutoStartProvider::class)
			&& class_exists(AutoStartCommand::class)
		;
	}

	/**
	 * @return DayAutoStartTarget|null null without the automatic start in work time tracking or when it fails to answer
	 */
	public function getTarget(int $userId, int $now): ?DayAutoStartTarget
	{
		if ($userId <= 0 || !$this->isApiAvailable())
		{
			return null;
		}

		try
		{
			$target = $this->readTarget($userId, $now);
		}
		catch (\Throwable)
		{
			return null;
		}

		return new DayAutoStartTarget(
			periodKey: $target->periodKey,
			kind: $target->kind,
			dayStartAt: $target->dayStartAt,
			windowFrom: $target->windowFrom,
			windowTo: $target->windowTo,
			isWorkingDay: $target->isWorkingDay,
			isBrowserStartAllowed: $target->isBrowserStartAllowed,
			dayState: $target->dayState,
			isAutoStartedInPeriod: $target->isAutoStartedInPeriod,
			autoStartRecordId: $target->autoStartRecordId,
			autoStartedAt: $target->autoStartedAt,
		);
	}

	/**
	 * Whether the current user may have his own work day started: the user is the current one, work time tracking is
	 * on as a tool of the portal and for him, and his role lets him manage his work time - the right timeman.V2.Record
	 * asks before a start. The command of the automatic start leaves the right to its caller.
	 */
	public function canManageOwnWorktime(int $userId): bool
	{
		global $USER;

		if ($userId <= 0 || !($USER instanceof \CUser) || (int)$USER->getId() !== $userId || !$this->isApiAvailable())
		{
			return false;
		}

		try
		{
			// CTimeMan::CanUse() behind isAvailable() adds the personal switch of the work time tracking of the user
			return BaseService::isAvailable()
				&& (new Settings())->isToolAvailable(Settings::TOOLS['worktime'])
				&& DependencyManager::getInstance()->getUserPermissionsManager($USER)->canManageWorktime()
			;
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	/**
	 * Starts the day of the employee by the automatic start, once per period of the target, under the lock work time
	 * tracking holds for the employee.
	 *
	 * @param int $now the moment the target is resolved at
	 * @return Result the data ['recordId' => int, 'startedAt' => int, 'periodKey' => string] of the started day, or
	 *     a single error with one of the REFUSAL_* codes
	 */
	public function start(int $userId, int $now): Result
	{
		if (!$this->isApiAvailable())
		{
			return self::refuse('The work time tracking of the portal has no automatic start', self::REFUSAL_FAILED);
		}

		try
		{
			$result = $this->runCommand($userId, $now);
		}
		catch (\Throwable $exception)
		{
			return self::refuse($exception->getMessage(), self::REFUSAL_FAILED);
		}

		if (!$result->isSuccess())
		{
			$error = $result->getErrors()[0] ?? null;

			return self::refuse(
				$error?->getMessage() ?? 'The day is not started',
				self::reasonOf($error?->getCode()),
			);
		}

		$data = $result->getData();

		return (new Result())->setData([
			'recordId' => (int)($data['recordId'] ?? 0),
			'startedAt' => (int)($data['startedAt'] ?? 0),
			'periodKey' => (string)($data['periodKey'] ?? ''),
		]);
	}

	protected function readTarget(int $userId, int $now): AutoStartTarget
	{
		return (new AutoStartProvider())->getTarget($userId, $now);
	}

	protected function runCommand(int $userId, int $now): Result
	{
		return (new AutoStartCommand($userId, $now))->run();
	}

	private static function reasonOf(int|string|null $code): string
	{
		return match ($code)
		{
			AutoStartCommand::ERROR_BUSY => self::REFUSAL_BUSY,
			AutoStartCommand::ERROR_OUT_OF_WINDOW => self::REFUSAL_OUT_OF_WINDOW,
			AutoStartCommand::ERROR_NOT_WORKING_DAY => self::REFUSAL_NOT_WORKING_DAY,
			AutoStartCommand::ERROR_DEVICE_NOT_ALLOWED => self::REFUSAL_DEVICE_NOT_ALLOWED,
			AutoStartCommand::ERROR_DAY_STATE => self::REFUSAL_DAY_STATE,
			default => self::REFUSAL_FAILED,
		};
	}

	private static function refuse(string $message, string $reason): Result
	{
		return (new Result())->addError(new Error($message, $reason));
	}
}
