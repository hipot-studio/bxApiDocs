<?php

namespace Bitrix\Sign\Agent\HandOut;

use Bitrix\Main\Application;
use Bitrix\Sign\Service\Container;
use Throwable;

/**
 * Builds result archives independently of the queue that issues documents. A large archive must not
 * hold the global issuing lock and stop every operation behind it.
 */
final class BuildArchiveAgent
{
	private const LOCK_NAME = 'sign_hand_out_archive';

	public static function getName(): string
	{
		return self::class . '::run();';
	}

	public static function run(): string
	{
		$connection = Application::getConnection();
		if (!$connection->lock(self::LOCK_NAME))
		{
			return self::getName();
		}

		try
		{
			Container::instance()->getHandOutQueueService()->buildArchives();
		}
		catch (Throwable $exception)
		{
			Container::instance()->getLogger('Agent')->error(
				'BuildArchiveAgent: {message}',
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
