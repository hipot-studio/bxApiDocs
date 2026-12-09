<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Reminder;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;

final class ReminderError
{
	public const ACCESS_DENIED = 'TASK_REMINDER_ACCESS_DENIED';
	public const TASK_NOT_FOUND = 'TASK_REMINDER_TASK_NOT_FOUND';
	public const TASK_COMPLETED = 'TASK_REMINDER_TASK_COMPLETED';
	public const RECIPIENTS_REQUIRED = 'TASK_REMINDER_RECIPIENTS_REQUIRED';
	public const RECIPIENT_NOT_ALLOWED = 'TASK_REMINDER_RECIPIENT_NOT_ALLOWED';
	public const RECIPIENTS_CONFLICT = 'TASK_REMINDER_RECIPIENTS_CONFLICT';
	public const DEADLINE_REQUIRED = 'TASK_REMINDER_DEADLINE_REQUIRED';
	public const INVALID_RULE = 'TASK_REMINDER_INVALID_RULE';
	public const INVALID_END = 'TASK_REMINDER_INVALID_END';
	public const NO_FUTURE_OCCURRENCE = 'TASK_REMINDER_NO_FUTURE_OCCURRENCE';
	public const REMIND_TIME_IN_PAST = 'TASK_REMINDER_REMIND_TIME_IN_PAST';
	public const DUPLICATE_INTERVAL = 'TASK_REMINDER_DUPLICATE_INTERVAL';
	public const INTERVAL_ALREADY_EXISTS = 'TASK_REMINDER_INTERVAL_ALREADY_EXISTS';
	public const OCCURRENCE_NOT_FOUND = 'TASK_REMINDER_OCCURRENCE_NOT_FOUND';
	public const SCOPE_REQUIRED = 'TASK_REMINDER_SCOPE_REQUIRED';
	public const CONFIRM_CLEAR_EXCEPTIONS = 'TASK_REMINDER_CONFIRM_CLEAR_EXCEPTIONS';
	public const SERIES_CHANGED = 'TASK_REMINDER_SERIES_CHANGED';
	public const SERIES_VERSION_REQUIRED = 'TASK_REMINDER_SERIES_VERSION_REQUIRED';
	public const EDIT_CONFLICT = 'REMINDER_EDIT_CONFLICT';
	public const OWNER_INACTIVE = 'TASK_REMINDER_OWNER_INACTIVE';
	public const LEGACY_RECURRING_UNSUPPORTED = 'TASK_REMINDER_LEGACY_RECURRING_UNSUPPORTED';

	public static function create(string $code, ?string $field = null, array $indexes = []): Error
	{
		$customData = [];
		if ($field !== null)
		{
			$customData['field'] = $field;
		}
		if (!empty($indexes))
		{
			$customData['indexes'] = array_values(array_unique(array_map('intval', $indexes)));
		}

		return new Error(
			(string)Loc::getMessage('TASKS_' . $code),
			$code,
			$customData,
		);
	}

	public static function createForUpdate(
		string $code,
		?string $field = null,
		array $indexes = [],
		?string $reason = null,
	): Error
	{
		$blockingData = self::blockingData($code, $reason);
		if (!empty($blockingData))
		{
			return new Error(
				(string)Loc::getMessage('TASKS_' . $code),
				$code,
				$blockingData,
			);
		}

		return self::create($code, $field, $indexes);
	}

	private static function blockingData(string $code, ?string $reason): array
	{
		return match ($code)
		{
			self::ACCESS_DENIED => self::formError('accessDenied', 'close'),
			self::TASK_NOT_FOUND => self::formError('taskNotFound', 'close'),
			self::TASK_COMPLETED => self::formError('taskCompleted', 'close'),
			self::SERIES_CHANGED => self::formError('changed', 'reloadAndReapply'),
			self::EDIT_CONFLICT => $reason === 'deleted'
				? self::formError('deleted', 'close')
				: self::formError('changed', 'reloadAndReapply'),
			self::OWNER_INACTIVE => self::formError('ownerInactive', 'close'),
			self::LEGACY_RECURRING_UNSUPPORTED => self::formError('legacyUnsupported', 'close'),
			default => [],
		};
	}

	private static function formError(string $reason, string $recoveryAction): array
	{
		return [
			'scope' => 'form',
			'blocking' => true,
			'reason' => $reason,
			'recoveryAction' => $recoveryAction,
		];
	}
}
