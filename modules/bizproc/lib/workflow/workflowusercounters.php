<?php

namespace Bitrix\Bizproc\Workflow;

use Bitrix\Bizproc\Api\Service\WorkflowCommentService;
use Bitrix\Bizproc\Integration\Im\WorkflowChatFeature;
use Bitrix\Im\V2\Reading\Counter\UserCountersCollector;
use Bitrix\Main\DI\ServiceLocator;

class WorkflowUserCounters
{
	private const TASK_COUNTER_CODE = 'bp_tasks';
	private const COMMENT_COUNTER_CODE = 'bp_wf_comments';
	private const WORKFLOW_COUNTER_CODE = 'bp_workflow';
	private const ALL_SITES = '**';

	/** im hands out up to a thousand chats a user has something unread in, and the badge is a hot path. */
	private const CHAT_IDS_BATCH_SIZE = 500;
	private readonly int $userId;
	private readonly string $siteId;
	private static array $isNeedSyncWorkflow = [];

	public function __construct(int $userId)
	{
		$this->userId = max($userId, 0);
		$this->siteId = self::ALL_SITES;

		if (!isset(self::$isNeedSyncWorkflow[$this->userId]))
		{
			[
				'task' => $task,
				'comment' => $comment,
				'workflow' => $workflow,
			] = $this->getCounters();

			$newWorkflow = ($task ?: 0) + ($comment ?: 0);

			self::$isNeedSyncWorkflow[$this->userId] = $workflow !== $newWorkflow;
		}
	}

	public function sync():void
	{
		// time to verify
		Entity\WorkflowUserCommentTable::verifyUserUnread($this->userId);

		$task = (int)(\CBPTaskService::getCounters($this->userId)['*'] ?? 0);

		$this->setTask($task);
		$this->setComment(self::getCommentUnread($this->userId));
	}

	/**
	 * Everything the user has not read of the discussions of processes: the chats the processes are
	 * discussed in now plus the remainder of the frozen storage of the unread. It is the source of
	 * bp_wf_comments and, through it, of bp_workflow.
	 */
	public static function getCommentUnread(int $userId): int
	{
		return self::getChatUnread($userId) + Entity\WorkflowUserCommentTable::getCountUserUnread($userId);
	}

	/**
	 * The same answer for a whole list of users. The rows of the frozen storage of the unread are summed
	 * for the list in one query; the counters of the chats stay a question per user, because im answers
	 * about one user at a time - UserCountersCollector takes a single identifier and has no counterpart
	 * for a list.
	 *
	 * @param array<int, int> $userIds
	 * @return array<int, int> user => everything they have not read of the discussions of processes
	 */
	public static function getCommentUnreadForUsers(array $userIds): array
	{
		$userIds = self::normalizeKnownUserIds($userIds);
		if (!$userIds)
		{
			return [];
		}

		$legacyUnread = Entity\WorkflowUserCommentTable::getCountUsersUnread($userIds);
		$chatUnread = self::getChatUnreadForUsers($userIds);

		$unread = [];
		foreach ($userIds as $userId)
		{
			$unread[$userId] = ($chatUnread[$userId] ?? 0) + ($legacyUnread[$userId] ?? 0);
		}

		return $unread;
	}

	/**
	 * The unread of the chats of processes alone. im keeps the counters of a user by chat, so what is
	 * needed of the module is only which of those chats belong to processes - and the question is asked
	 * of the chats that carry something unread, never of the whole table of pairs.
	 */
	private static function getChatUnread(int $userId): int
	{
		return self::getChatUnreadForUsers([$userId])[$userId] ?? 0;
	}

	/**
	 * The same for a list of users. im answers about one user at a time, so the counters of the chats are
	 * still asked of it user by user, but which of those chats belong to processes is one question for the
	 * whole list: the chats the users carry something unread in are put together and the pairs are read
	 * once over the union.
	 *
	 * @param list<int> $userIds
	 * @return array<int, int>
	 */
	private static function getChatUnreadForUsers(array $userIds): array
	{
		$unread = array_fill_keys($userIds, 0);
		if (!$userIds || !WorkflowChatFeature::isAvailable())
		{
			return $unread;
		}

		$collector = ServiceLocator::getInstance()->get(UserCountersCollector::class);

		$counters = [];
		$chatIds = [];
		foreach ($userIds as $userId)
		{
			if ($userId <= 0)
			{
				continue;
			}

			$counters[$userId] = $collector->get($userId);
			foreach ($counters[$userId]->getChatIds() as $chatId)
			{
				$chatIds[(int)$chatId] = (int)$chatId;
			}
		}

		$processChats = self::filterProcessChats($chatIds);
		if (!$processChats)
		{
			return $unread;
		}

		foreach ($counters as $userId => $userCounters)
		{
			foreach ($userCounters->getChatIds() as $chatId)
			{
				$chatId = (int)$chatId;
				if (isset($processChats[$chatId]))
				{
					$unread[$userId] += $userCounters->getByChatId($chatId)?->counter ?? 0;
				}
			}
		}

		return $unread;
	}

	/**
	 * The processes whose chat holds something the user has not read: what the presets of the list of
	 * processes pick a process by besides the remainder of the frozen storage of the unread. The chats come
	 * from the counters of im, the same ones the badge is counted from ({@see getChatUnreadForUsers()}), so
	 * a process is picked exactly when its chat adds to the badge. A portal the chat is switched off on, and
	 * a user with nothing unread in any chat, answer with an empty list and ask the module nothing.
	 *
	 * @return list<string>
	 */
	public static function getWorkflowIdsWithUnreadChat(int $userId): array
	{
		if ($userId <= 0 || !WorkflowChatFeature::isAvailable())
		{
			return [];
		}

		$counters = ServiceLocator::getInstance()->get(UserCountersCollector::class)->get($userId);

		$chatIds = [];
		foreach ($counters->getChatIds() as $chatId)
		{
			$chatId = (int)$chatId;
			if (($counters->getByChatId($chatId)?->counter ?? 0) > 0)
			{
				$chatIds[] = $chatId;
			}
		}

		$workflowIds = [];
		foreach (array_chunk($chatIds, self::CHAT_IDS_BATCH_SIZE) as $chunk)
		{
			$rows = Entity\WorkflowChatTable::query()
				->setSelect(['WORKFLOW_ID'])
				->whereIn('CHAT_ID', $chunk)
				->fetchAll()
			;

			foreach ($rows as $row)
			{
				$workflowIds[] = (string)$row['WORKFLOW_ID'];
			}
		}

		return $workflowIds;
	}

	/**
	 * Which of the chats belong to processes.
	 *
	 * @param array<int, int> $chatIds
	 * @return array<int, true>
	 */
	private static function filterProcessChats(array $chatIds): array
	{
		$processChats = [];
		foreach (array_chunk(array_values($chatIds), self::CHAT_IDS_BATCH_SIZE) as $chunk)
		{
			$rows = Entity\WorkflowChatTable::query()
				->setSelect(['CHAT_ID'])
				->whereIn('CHAT_ID', $chunk)
				->fetchAll()
			;

			foreach ($rows as $row)
			{
				$processChats[(int)$row['CHAT_ID']] = true;
			}
		}

		return $processChats;
	}

	public function incrementTask(int $increment = 1): void
	{
		if ($increment <= 0)
		{
			return;
		}

		$this->syncWorkflowIfNeed();
		$this->increment(self::TASK_COUNTER_CODE, $increment);
		$this->increment(self::WORKFLOW_COUNTER_CODE, $increment);
	}

	public function decrementTask(int $decrement = 1): void
	{
		if ($decrement <= 0)
		{
			return;
		}

		$this->syncWorkflowIfNeed();
		$this->decrement(self::TASK_COUNTER_CODE, $decrement);
		$this->decrement(self::WORKFLOW_COUNTER_CODE, $decrement);
	}

	public function incrementComment(int $increment = 1): void
	{
		if ($increment <= 0)
		{
			return;
		}

		$this->syncWorkflowIfNeed();
		$this->increment(self::COMMENT_COUNTER_CODE, $increment);
		$this->increment(self::WORKFLOW_COUNTER_CODE, $increment);
	}

	public function decrementComment(int $decrement = 1): void
	{
		if ($decrement <= 0)
		{
			return;
		}

		$this->syncWorkflowIfNeed();
		$this->decrement(self::COMMENT_COUNTER_CODE, $decrement);
		$this->decrement(self::WORKFLOW_COUNTER_CODE, $decrement);
	}

	public function setTask(int $value = 0): void
	{
		if ($value < 0)
		{
			return;
		}

		$task = $this->get(self::TASK_COUNTER_CODE);
		if ($task !== $value)
		{
			$this->set(self::TASK_COUNTER_CODE, $value);
		}

		$this->syncWorkflow();
	}

	/**
	 * The comment counters of a whole list of users moved by what the discussion itself did: a message
	 * raises the badge of everyone it is unread for by one, and that is the delta written. Every user goes
	 * the single user path - the merge of main adds the delta to the stored value in the base, so two
	 * comments written into one chat at the same moment add up to two instead of overwriting one another.
	 *
	 * The badge stays a derived number and is not repaired here; a reading of it that has drifted is put
	 * right by {@see sync()}, which the list of processes runs when it is opened.
	 *
	 * @param array<int, int> $deltas user => how much the message moves their badge
	 */
	public static function changeCommentForUsers(array $deltas): void
	{
		foreach (self::normalizeDeltas($deltas) as $userId => $delta)
		{
			if ($delta > 0)
			{
				(new self($userId))->incrementComment($delta);
			}
			elseif ($delta < 0)
			{
				(new self($userId))->decrementComment(-$delta);
			}
		}
	}

	/**
	 * Writes the badges as absolute numbers, which is the opposite of what {@see changeCommentForUsers()}
	 * does and is safe only where the caller has no delta to write: a value counted anew carries the
	 * reading it was counted from, so a raise arriving between that reading and this write is lost until
	 * the nearest alignment. The method is public and the caution lived only at the side of the caller
	 * ({@see WorkflowCommentService::writeBadges()}); it belongs here too, because the next caller will
	 * read this and not that.
	 *
	 * Every user goes the single user path of {@see setComment()}: bp_wf_comments is written where it
	 * differs and bp_workflow is kept equal to the sum of the two counters.
	 *
	 * @param array<int, int> $badges user => what they have not read of the discussions of processes
	 */
	public static function setCommentForUsers(array $badges): void
	{
		foreach (self::normalizeBadges($badges) as $userId => $badge)
		{
			(new self($userId))->setComment($badge);
		}
	}

	public function setComment(int $value = 0): void
	{
		if ($value < 0)
		{
			return;
		}

		$comment = $this->get(self::COMMENT_COUNTER_CODE);
		if ($comment !== $value)
		{
			$this->set(self::COMMENT_COUNTER_CODE, $value);
		}

		$this->syncWorkflow();
	}

	public function getTask(): int
	{
		return (int)$this->get(self::TASK_COUNTER_CODE);
	}

	public function getComment(): int
	{
		return (int)$this->get(self::COMMENT_COUNTER_CODE);
	}

	private function syncWorkflowIfNeed(): void
	{
		if (self::$isNeedSyncWorkflow[$this->userId])
		{
			$this->syncWorkflow();
			self::$isNeedSyncWorkflow[$this->userId] = false;
		}
	}

	private function syncWorkflow(): void
	{
		[
			'task' => $task,
			'comment' => $comment,
			'workflow' => $workflow,
		] = $this->getCounters();

		$newWorkflow = ($task ?: 0) + ($comment ?: 0);
		if ($newWorkflow !== $workflow)
		{
			$this->set(self::WORKFLOW_COUNTER_CODE, $newWorkflow);
		}
	}

	/**
	 * @param array<int, mixed> $userIds
	 * @return list<int>
	 */
	private static function normalizeUserIds(array $userIds): array
	{
		return array_values(array_unique(array_map(static fn($userId) => max((int)$userId, 0), $userIds)));
	}

	/**
	 * @param array<int, mixed> $userIds
	 * @return list<int>
	 */
	private static function normalizeKnownUserIds(array $userIds): array
	{
		return array_values(array_filter(self::normalizeUserIds($userIds), static fn($userId) => $userId > 0));
	}

	/**
	 * @param array<int, mixed> $deltas
	 * @return array<int, int>
	 */
	private static function normalizeDeltas(array $deltas): array
	{
		$normalized = [];
		foreach ($deltas as $userId => $delta)
		{
			$userId = (int)$userId;
			if ($userId > 0)
			{
				$normalized[$userId] = (int)$delta;
			}
		}

		return $normalized;
	}

	/**
	 * The list of badges as the write takes it: known users and counts that are not below zero, which is
	 * what setComment() lets through one at a time.
	 *
	 * @param array<int, mixed> $badges
	 * @return array<int, int>
	 */
	private static function normalizeBadges(array $badges): array
	{
		$normalized = [];
		foreach ($badges as $userId => $value)
		{
			$userId = (int)$userId;
			$value = (int)$value;

			if ($userId > 0 && $value >= 0)
			{
				$normalized[$userId] = $value;
			}
		}

		return $normalized;
	}

	private function getCounters(): array
	{
		$task = $this->get(self::TASK_COUNTER_CODE);
		$comment = $this->get(self::COMMENT_COUNTER_CODE);
		$workflow = $this->get(self::WORKFLOW_COUNTER_CODE);

		return [
			'task' => $task,
			'comment' => $comment,
			'workflow' => $workflow,
		];
	}

	private function increment(string $code, int $increment): void
	{
		\CUserCounter::Increment($this->userId, $code, $this->siteId, true, $increment);
	}

	private function decrement(string $code, int $decrement): void
	{
		\CUserCounter::Decrement($this->userId, $code, $this->siteId, true, $decrement);
	}

	private function set(string $code, int $value): void
	{
		\CUserCounter::Set($this->userId, $code, $value, $this->siteId);
	}

	private function get(string $code): false|int
	{
		return \CUserCounter::GetValue($this->userId, $code, $this->siteId);
	}
}
