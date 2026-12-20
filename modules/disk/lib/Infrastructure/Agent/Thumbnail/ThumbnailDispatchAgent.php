<?php
declare(strict_types=1);

namespace Bitrix\Disk\Infrastructure\Agent\Thumbnail;

use Bitrix\Disk\Infrastructure\Agent\BaseDiskAgent;
use Bitrix\Disk\Infrastructure\Agent\RunResult;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Disk\Internal\Service\Thumbnail\ThumbnailDispatcher;

/**
 * Runs a tick of the queue of background thumbnails every minute.
 */
class ThumbnailDispatchAgent extends BaseDiskAgent
{
	/**
	 * {@inheritDoc}
	 *
	 * The agent stays registered whatever the tick found: an empty queue is the ordinary state of a portal.
	 */
	protected function runInternal(): RunResult
	{
		try
		{
			(new ThumbnailDispatcher())->dispatch();
		}
		catch (\Throwable $exception)
		{
			LoggerFactory::create(id: 'thumbnail', feature: 'thumbnail')->error(
				'Thumbnail dispatch failed: {message}',
				['message' => $exception->getMessage()],
			);
		}

		return new RunResult(true);
	}
}
