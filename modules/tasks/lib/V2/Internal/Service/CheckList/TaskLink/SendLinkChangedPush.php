<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink;

use Bitrix\Tasks\V2\Internal\Integration\Pull\Push;
use Bitrix\Tasks\V2\Internal\Repository\TaskMemberRepositoryInterface;

/**
 * Tells the participants of a source task that the links of these items have changed.
 *
 * The event carries the fact and nothing else: what became of a link the card reads back through the link list of
 * the task, where the right to see the derived task is decided as well. That is why one payload goes to everyone —
 * it gives away nothing that the read model would keep from a recipient.
 */
class SendLinkChangedPush
{
	public function __construct(
		private readonly Push\Service $pushService,
		private readonly TaskMemberRepositoryInterface $taskMemberRepository,
	)
	{
	}

	/**
	 * @param int[] $itemIds
	 */
	public function __invoke(int $sourceTaskId, array $itemIds): void
	{
		$itemIds = array_values(array_unique(array_map('intval', $itemIds)));
		if ($itemIds === [])
		{
			return;
		}

		$recipients = $this->getParticipants($sourceTaskId);
		if ($recipients === [])
		{
			return;
		}

		$this->send($recipients, new Push\CheckListLinkUpdated(taskId: $sourceTaskId, itemIds: $itemIds));
	}

	/**
	 * @param int[] $recipients
	 */
	protected function send(array $recipients, Push\AbstractPayload $payload): void
	{
		$this->pushService->send($recipients, $payload);
	}

	/**
	 * @return int[]
	 */
	private function getParticipants(int $taskId): array
	{
		return array_values(array_unique(array_map('intval', $this->taskMemberRepository->get($taskId)->getIds())));
	}
}
