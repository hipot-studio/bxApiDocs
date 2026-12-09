<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink;

use Bitrix\Main\Application;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Throwable;

/**
 * Gathers the items whose link changed during the request and tells each source task about its own once.
 *
 * The marks are made inside a transaction, so an announcement issued right there would name a change that may
 * still roll back; after the commit the same announcement is true. The first mark of a wave buys one background
 * job for all of them, and it is of normal priority on purpose: pull sends from a job of a lower one, so by the
 * time it runs the events of this wave are already in its registry and do not wait for the next request.
 *
 * The buffer neither reads nor decides anything — whoever marks an item already knows both numbers.
 */
class ItemLinkChangeBuffer
{
	/** @var array<int, array<int, true>> ids of the marked items, keyed by their source task */
	private array $changedItems = [];

	public function __construct(
		private readonly Application $application,
		private readonly SendLinkChangedPush $sendPush,
	)
	{
	}

	public function markChanged(int $sourceTaskId, int $itemId): void
	{
		if ($this->changedItems === [])
		{
			$this->application->addBackgroundJob(job: $this, priority: Application::JOB_PRIORITY_NORMAL);
		}

		$this->changedItems[$sourceTaskId][$itemId] = true;
	}

	public function __invoke(): void
	{
		$changedItems = $this->changedItems;

		// emptied before the first sending, so that a mark made from another background job buys its own one
		$this->changedItems = [];

		foreach ($changedItems as $sourceTaskId => $itemIds)
		{
			try
			{
				($this->sendPush)($sourceTaskId, array_keys($itemIds));
			}
			catch (Throwable $exception)
			{
				// the tasks of a wave are independent: one that cannot be told is no reason to fail the rest
				LogFacade::logThrowable($exception);
			}
		}
	}
}
