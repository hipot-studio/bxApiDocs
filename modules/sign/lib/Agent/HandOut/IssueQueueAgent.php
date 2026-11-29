<?php

namespace Bitrix\Sign\Agent\HandOut;

use Bitrix\Main\Application;
use Bitrix\Sign\Service\Container;
use Throwable;

/**
 * Background of the hand-out queue: it serves a batch of waiting positions per call and closes the
 * operations whose waiting term has run out. The queue is drained by an agent because the build of a
 * copy is synchronous on the side of the signing service, and a group of employees would never be
 * served inside the request that started the hand-out.
 */
final class IssueQueueAgent
{
	private const LOCK_NAME = 'sign_hand_out_queue';

	public static function getName(): string
	{
		return self::class . '::run();';
	}

	/**
	 * The step is guarded by a named lock: two overlapping calls would take the same waiting positions
	 * and build a second copy for the same recipient. The step is skipped, not delayed, when the lock is
	 * held - the positions stay in the queue and the next call serves them.
	 *
	 * The term of the operations is checked before the queue is drained, so a position of an operation
	 * already declared failed does not start an issue behind the back of the initiator.
	 */
	public static function run(): string
	{
		$connection = Application::getConnection();
		if (!$connection->lock(self::LOCK_NAME))
		{
			return self::getName();
		}

		try
		{
			$queueService = Container::instance()->getHandOutQueueService();
			$queueService->expireOutdated();
			$queueService->drainQueue();
		}
		catch (Throwable $exception)
		{
			Container::instance()->getLogger('Agent')->error(
				'IssueQueueAgent: {message}',
				['message' => $exception->getMessage()],
			);
		}
		finally
		{
			$connection->unlock(self::LOCK_NAME);
		}

		return self::getName();
	}
}
