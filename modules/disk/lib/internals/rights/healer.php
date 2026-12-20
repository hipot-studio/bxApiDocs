<?php

namespace Bitrix\Disk\Internals\Rights;

use Bitrix\Main\Application;
use Throwable;

final class Healer
{
	/**
	 * Returns the fully qualified name of this class.
	 * @return string
	 */
	public static function className()
	{
		return get_called_class();
	}

	/**
	 * Restarts setup sessions which were pending.
	 *
	 * @return string
	 */
	public static function restartSetupSession()
	{
		$portion = 3;
		$maxExecutionTime = 10;
		$startTime = time();

		$rows = SetupSession::getList(array(
			'filter' => array(
				'=STATUS' => SetupSession::STATUS_STARTED,
				'=IS_EXPIRED' => true,
			),
			'limit' => $portion,
		));

		foreach ($rows as $row)
		{
			if(time() - $startTime > $maxExecutionTime)
			{
				break;
			}
			
			/** @var SetupSession $setupSession */
			$setupSession = SetupSession::buildFromArray($row);
			try
			{
				$setupSession->forkAndRestart();
			}
			catch (Throwable $exception)
			{
				Application::getInstance()->getExceptionHandler()->writeToLog($exception);
				self::markAsBadAfterFailedRestart((int)$setupSession->getId());
			}

			break;
		}
		
		return static::className() . "::restartSetupSession();";
	}

	/**
	 * Marks as bad the session whose restart failed, so the agent does not pick it again,
	 * and the sessions this restart has started before failing.
	 * The daily agent markBadSetupSession() deletes their tmp simple rights.
	 *
	 * @param int $sessionId Id of the session whose restart failed.
	 * @return void
	 */
	private static function markAsBadAfterFailedRestart(int $sessionId): void
	{
		$sessionIds = [$sessionId];
		$children = Table\RightSetupSessionTable::getList([
			'select' => ['ID'],
			'filter' => [
				'=PARENT_ID' => $sessionId,
				'=STATUS' => SetupSession::STATUS_STARTED,
			],
		]);
		foreach ($children as $child)
		{
			$sessionIds[] = (int)$child['ID'];
		}

		foreach ($sessionIds as $id)
		{
			Table\RightSetupSessionTable::update($id, [
				'STATUS' => SetupSession::STATUS_BAD,
			]);
		}
	}

	/**
	 * Marks as bad sessions which were calculated without success many times and
	 * deletes tmp simple rights by these sessions.
	 *
	 * @return string
	 */
	public static function markBadSetupSession()
	{
		Table\RightSetupSessionTable::markAsBad();

		return static::className() . "::markBadSetupSession();";
	}
}