<?php

namespace Bitrix\StaffTrack\Internal\Integration\Main;

use Bitrix\StaffTrack\Internal\Service\Office\UnassignedEmployeesCache;
use Bitrix\StaffTrack\Public\Command\Office\ReleaseOfficeManager;

/**
 * The events of the accounts of the core that may take a person out of the active employees: an update of
 * the activity (a dismissal, a deactivation, a restoration) or of the departments (a move to the extranet
 * or to the collabers), and the removal of an account. Whether the person actually stopped being eligible is
 * decided by {@see ReleaseOfficeManager}; a restoration runs it too and changes nothing.
 *
 * The handlers run inside the update of the user: a failure of the release is logged and never thrown back.
 *
 * @phpstan-consistent-constructor
 */
class UserEventHandler
{
	public static function onAfterUserAdd(mixed $fields): void
	{
		if (!is_array($fields) || empty($fields['RESULT']))
		{
			return;
		}

		(new static())->resetUnassignedEmployees();
	}

	/**
	 * @param mixed $fields the fields of CUser::Update with its `ID` and `RESULT`
	 */
	public static function onAfterUserUpdate(mixed $fields): void
	{
		if (
			!is_array($fields)
			|| empty($fields['RESULT'])
			|| !(array_key_exists('ACTIVE', $fields) || array_key_exists('UF_DEPARTMENT', $fields))
		)
		{
			return;
		}

		$userId = is_scalar($fields['ID'] ?? null) ? (int)$fields['ID'] : 0;
		if ($userId > 0)
		{
			self::handleChangeOf($userId);
		}
	}

	public static function onAfterUserDelete(mixed $id): void
	{
		$userId = is_scalar($id) ? (int)$id : 0;
		if ($userId > 0)
		{
			self::handleChangeOf($userId);
		}
	}

	private static function handleChangeOf(int $userId): void
	{
		$handler = new static();
		$handler->resetUnassignedEmployees();
		$handler->release($userId);
	}

	protected function resetUnassignedEmployees(): void
	{
		UnassignedEmployeesCache::clean();
	}

	protected function createCommand(): ReleaseOfficeManager
	{
		return new ReleaseOfficeManager();
	}

	/**
	 * The class of a failure and the frame it was raised in, never its message: a storage error carries the
	 * query it failed on.
	 */
	protected function logFailure(string $reason): void
	{
		AddMessage2Log(static::class . ' failed to release an office manager: ' . $reason, 'stafftrack');
	}

	private function release(int $userId): void
	{
		try
		{
			$this->createCommand()->execute($userId);
		}
		catch (\Throwable $exception)
		{
			try
			{
				$this->logFailure($exception::class . ' at ' . $exception->getFile() . ':' . $exception->getLine());
			}
			catch (\Throwable)
			{
			}
		}
	}
}
