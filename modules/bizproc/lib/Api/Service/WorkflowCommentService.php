<?php

namespace Bitrix\Bizproc\Api\Service;

use Bitrix\Bizproc\Api\Request\WorkflowCommentService\CommentRequest;
use Bitrix\Bizproc\Api\Request\WorkflowCommentService\MarkAsReadRequest;
use Bitrix\Bizproc\Api\Request\WorkflowCommentService\AddSystemCommentRequest;
use Bitrix\Bizproc\Api\Response\WorkflowCommentService\AddSystemCommentResponse;
use Bitrix\Bizproc\Integration\Im\WorkflowChatFeature;
use Bitrix\Bizproc\Integration\Push\CommentPush;
use Bitrix\Bizproc\Integration\Push\Dto\UserCounter;
use Bitrix\Bizproc\Integration\Push\WorkflowPush;
use Bitrix\Bizproc\Internal\Event\WorkflowCommentEvent;
use Bitrix\Bizproc\Public\Event\Payload\WorkflowCommentInfo;
use Bitrix\Bizproc\Workflow\Entity\WorkflowChatTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowUserTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowUserCommentTable;
use Bitrix\Bizproc\Workflow\WorkflowUserCounters;
use Bitrix\Im\Model\MessageTable;
use Bitrix\Im\V2\Chat as ImChat;
use Bitrix\Im\V2\Reading\Counter\CountersProvider;
use Bitrix\Im\V2\Reading\Reader;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Forum;

class WorkflowCommentService
{
	private const ERROR_COMMENTS_READ_ONLY = 'WORKFLOW_COMMENTS_READ_ONLY';

	/**
	 * The unread of a page of processes, counted whole by {@see primeUnreadCounters()} and shared out by
	 * the rows. It lives for the request and belongs to no instance of the service: the consumers that ask
	 * about one process at a time make a service of their own for every row.
	 *
	 * @var array<int, array<string, int>> user => (process => unread)
	 */
	private static array $primedUnreadCounters = [];

	/**
	 * The services of im the discussion is read and counted through. They are taken in, so a test may hand
	 * its own, and the production default is asked of the container at the point of use and not in the
	 * constructor: the service is made anew for every row of a page of processes, while im is only asked
	 * where a chat is really walked - and on a portal the feature has not reached these classes are not
	 * loaded at all ({@see WorkflowChatFeature::isAvailable()}), so taking them eagerly would break every
	 * caller a chat never concerned.
	 */
	private ?Reader $reader = null;
	private ?CountersProvider $countersProvider = null;

	public function __construct(?Reader $reader = null, ?CountersProvider $countersProvider = null)
	{
		$this->reader = $reader;
		$this->countersProvider = $countersProvider;
	}

	private function getReader(): Reader
	{
		return $this->reader ??= ServiceLocator::getInstance()->get(Reader::class);
	}

	private function getCountersProvider(): CountersProvider
	{
		return $this->countersProvider ??= ServiceLocator::getInstance()->get(CountersProvider::class);
	}

	/**
	 * A comment written the way the old mechanism wrote them - through the bridge of the forum or from the
	 * feed of news. Once the discussion of a process is held in its chat, the storage of the unread of the
	 * old mechanism is frozen: the row is not written and the counter of the user is not raised, because
	 * both are then counted from the chat. The signal and the push keep their word in either state.
	 */
	public function registerComment(CommentRequest $comment): void
	{
		if (!$this->isCorrectRequest($comment))
		{
			return;
		}

		WorkflowUserTable::touchAuthor($comment->workflowId);

		$toIncrement = $this->getRecipientsByComment($comment);
		if ($toIncrement)
		{
			if (!WorkflowChatFeature::isAvailable())
			{
				WorkflowUserCommentTable::incrementUnreadCounter($comment->workflowId, $toIncrement);
				$this->incrementUsersCounters($toIncrement);
			}

			$this->pushCounters($comment->workflowId, $toIncrement);

			(new WorkflowCommentEvent(
				WorkflowCommentEvent::EVENT_COMMENT_ADDED,
				$comment->workflowId,
				$comment->authorId,
				$this->getCommentInfo($comment->workflowId),
			))->send();

			$this->callDocumentServiceFallback('onWorkflowCommentAdded', $comment->workflowId, $comment->authorId);
		}
	}

	/**
	 * The counterpart of registerComment(): with the storage of the unread frozen nothing is taken off it,
	 * and the decrement by the date of the comment - the one that has never told the row of the deleted
	 * comment from the rows of its neighbours - is not reached at all.
	 */
	public function unRegisterComment(CommentRequest $comment): void
	{
		if (!$this->isCorrectRequest($comment))
		{
			return;
		}

		$userIds = [];
		if (!WorkflowChatFeature::isAvailable())
		{
			$userIds = WorkflowUserCommentTable::decrementUnreadCounterByDate($comment->workflowId, $comment->created);
			$this->decrementUsersCounters($userIds);
		}

		$this->pushCounters($comment->workflowId, $userIds);

		(new WorkflowCommentEvent(
			WorkflowCommentEvent::EVENT_COMMENT_DELETED,
			$comment->workflowId,
			$comment->authorId,
			$this->getCommentInfo($comment->workflowId),
		))->send();

		$this->callDocumentServiceFallback('onWorkflowCommentDeleted', $comment->workflowId, $comment->authorId);
	}

	/**
	 * The discussion of the process read by the user: the chat of it, when it has one and the request asks
	 * for it ({@see MarkAsReadRequest::$chatIncluded}), and whatever the old storage still holds for that
	 * user.
	 *
	 * The signal of reading comes from the chat itself - im raises OnAfterReadAllMessages and the handler
	 * of the module publishes it - so it is raised here only when the chat does not raise it: a portal
	 * without im, and a process whose discussion never moved, must stay visible to the subscribers. So must
	 * the accumulated comments read through without the chat ({@see MarkAsReadRequest::$chatIncluded}) by a
	 * user who has already read the chat: "everything read" is decided by the chat alone, the history is
	 * frozen, and the chat read earlier keeps quiet now - so the signal comes from here, once.
	 */
	public function markAsRead(MarkAsReadRequest $markRead): void
	{
		self::dropPrimedUnreadCounters();

		$chatId = (new WorkflowChatService())->getChatId($markRead->workflowId);
		$hasLegacyUnread = (bool)WorkflowUserCommentTable::query()
			->setFilter([
				'=WORKFLOW_ID' => $markRead->workflowId,
				'=USER_ID' => $markRead->userId,
			])
			->fetch()
		;

		$chatRead = $chatId && $markRead->chatIncluded;
		if ($chatRead)
		{
			$this->getReader()->readAllInChat($chatId, $markRead->userId);
		}

		if ($hasLegacyUnread)
		{
			$signalFromHere = !$chatRead
				&& (!$chatId || $this->getChatUnreadCount($markRead->workflowId, $markRead->userId) === 0)
			;
			if ($signalFromHere)
			{
				(new WorkflowCommentEvent(
					WorkflowCommentEvent::EVENT_ALL_COMMENT_VIEWED,
					$markRead->workflowId,
					$markRead->userId,
					$this->getCommentInfo($markRead->workflowId),
				))->send();

				$this->callDocumentServiceFallback(
					'onWorkflowAllCommentViewed',
					$markRead->workflowId,
					$markRead->userId,
				);
			}

			// After the signal and not before it: the info of the signal is counted when the subscriber asks,
			// and a subscriber told about a discussion must still find the user in it.
			WorkflowUserCommentTable::delete([
				'WORKFLOW_ID' => $markRead->workflowId,
				'USER_ID' => $markRead->userId,
			]);
		}

		if ($chatRead || $hasLegacyUnread)
		{
			$this->updateReaderCounters($markRead->workflowId, $markRead->userId);
		}
	}

	/**
	 * @deprecated The comment of the system does not move to the chat of a process: once the discussion is
	 * held there, the accumulated comments are history and take nothing new, so the method writes nothing and
	 * answers with an error. It is kept - and not removed - only so that a call from outside the module comes
	 * back with an answer instead of a fatal; the removal is the cleanup that follows the release. A portal
	 * the chat of a process has not reached writes the comment of the system as it always has.
	 */
	public function addSystemComment(AddSystemCommentRequest $comment): AddSystemCommentResponse
	{
		$response = new AddSystemCommentResponse();

		if (WorkflowChatFeature::isAvailable())
		{
			$response->addError(
				new Error('the accumulated comments of the workflow are read only', self::ERROR_COMMENTS_READ_ONLY),
			);

			return $response;
		}

		if (!Loader::includeModule('forum'))
		{
			$response->addError(new Error('no forum here')); // TODO

			return $response;
		}

		$workflowIdInt = \CBPStateService::getWorkflowIntegerId($comment->workflowId);

		$feed = new Forum\Comments\Feed(
			\CBPHelper::getForumId(),
			[
				'type' => 'WF',
				'id' => $workflowIdInt,
				'xml_id' => 'WF_' . $comment->workflowId,
			],
			$comment->authorId,
		);

		if (!$feed->addServiceComment([
			'POST_MESSAGE' => $comment->message,
		]))
		{
			$response->addErrors($feed->getErrors());
		}
		else
		{
			WorkflowUserCommentTable::incrementUnreadCounter(
				$comment->workflowId,
				[$comment->authorId],
				WorkflowUserCommentTable::COMMENT_TYPE_SYSTEM
			);
			$this->incrementUsersCounters([$comment->authorId]);
			$this->pushCounters($comment->workflowId, [$comment->authorId]);
		}

		return $response;
	}

	private function getRecipientsByComment(CommentRequest $comment): array
	{
		return $this->getCommentRecipients($comment->workflowId, $comment->authorId, $comment->mentionUserIds);
	}

	/**
	 * Whom the unread of a comment of the process is addressed to: the mentioned participants, failing them
	 * the performers of running tasks, failing those the author of the process. The chain is the one the
	 * module has always shared the unread by, and it decides more than the unread itself - a process it
	 * answers with nobody for publishes no signal about a comment at all.
	 *
	 * @param array<int, int> $mentionUserIds
	 * @return list<int>
	 */
	public function getCommentRecipients(string $workflowId, int $excludedUserId = 0, array $mentionUserIds = []): array
	{
		$workflowUsers = $this->getWorkflowUsers($workflowId);
		unset($workflowUsers[$excludedUserId]);

		if (!$workflowUsers)
		{
			return [];
		}

		$mentions = array_map(static fn($userId) => (int)$userId, $mentionUserIds);
		$directly = array_values(array_intersect($mentions, array_keys($workflowUsers)));

		if ($directly)
		{
			return $directly;
		}

		//send to active users
		$activeUsers = array_filter(
			$workflowUsers,
			static fn ($user) => $user['TASK_STATUS'] === WorkflowUserTable::TASK_STATUS_ACTIVE,
		);

		if ($activeUsers)
		{
			return array_keys($activeUsers);
		}

		$author = array_filter(
			$workflowUsers,
			static fn ($user) => $user['IS_AUTHOR'] === 1,
		);

		return array_keys($author);
	}

	/**
	 * Whose badge the discussion of the process moves, which is a different question from whom the unread
	 * of a comment is addressed to ({@see getCommentRecipients()}): the badge counts what a user has not
	 * read in every chat of a process they hold a relation of
	 * ({@see WorkflowUserCounters::getCommentUnread()}), so the delta written and the push sent must name
	 * that same set. The members of the chat are the source of truth here and the rows of participation are
	 * not, because the two drift apart by design and for the whole life of a running process: the starter
	 * is a member of the chat from the moment it appears, while their row of participation is written only
	 * when the process ends - CBPWorkflow::syncStatus() skips Created and Running. Counted by the rows, the
	 * badge of the starter would sit still under every comment and then jump at the nearest sync().
	 *
	 * The rows are kept alongside and not dropped: a process with no chat - a portal the feature is off on,
	 * and one nobody has written about yet - carries the unread of the old storage, which is held by user
	 * and by process and by nothing else.
	 *
	 * @return list<int>
	 */
	private function getCounterAudience(string $workflowId): array
	{
		$userIds = array_map('intval', WorkflowUserTable::getUserIdsByWorkflowId($workflowId));

		$chatId = (new WorkflowChatService())->getChatId($workflowId);
		if ($chatId)
		{
			// The relations as im hands them out, the same view the unread of the chat is counted by, so
			// nobody whose badge moves is left out of the list.
			$userIds = array_merge($userIds, ImChat::getInstance($chatId)->getRelations()->getUserIds());
		}

		return array_values(array_unique(array_filter($userIds, static fn($userId) => $userId > 0)));
	}

	private function getWorkflowUsers(string $workflowId): array
	{
		$result = WorkflowUserTable::getList([
			'select' => ['USER_ID', 'IS_AUTHOR', 'TASK_STATUS'],
			'filter' => ['=WORKFLOW_ID' => $workflowId],
		]);

		$users = [];

		while ($row = $result->fetch())
		{
			$users[(int)$row['USER_ID']] = [
				'IS_AUTHOR' => (int)$row['IS_AUTHOR'],
				'TASK_STATUS' => (int)$row['TASK_STATUS'],
			];
		}

		return $users;
	}

	private function isCorrectRequest(CommentRequest $comment): bool
	{
		return (
			$comment->workflowId
			&& $comment->authorId
			&& WorkflowStateTable::exists($comment->workflowId)
		);
	}

	/**
	 * The three numbers of the discussion of the process, to everyone taking part in it. The shape has not
	 * changed - the same command, the same tag and the same keys the panel of counters of the web and the
	 * mobile screen read - only where the numbers come from: the chat of the process plus what the old
	 * storage still holds. Called from the handlers of the events of the chat as well.
	 *
	 * @param array<int, int> $touchUserIds whose row of participation is marked as touched
	 */
	public function pushCounters(string $workflowId, array $touchUserIds): void
	{
		self::dropPrimedUnreadCounters();

		$userIds = $this->getCounterAudience($workflowId);
		$this->pushCountersToUsers($workflowId, $userIds, []);

		WorkflowUserTable::touchWorkflowUsers($workflowId, $touchUserIds);
	}

	/**
	 * The push itself, to the users named and to nobody else. Everything a user does not decide - the total
	 * of the discussion, the rows of the old storage and the unread of the chat - is taken before the loop
	 * and for the whole list at once.
	 *
	 * What travels in the push is the badge counted anew, the very number written to b_user_counter
	 * ({@see writeBadges()}) when the caller hands it over, and counted here when it does not.
	 *
	 * @param array<int, int> $userIds
	 * @param array<int, int> $badges
	 */
	private function pushCountersToUsers(string $workflowId, array $userIds, array $badges): void
	{
		$all = $this->getCommentCount($workflowId);
		$legacyUnread = $this->getLegacyUnread($workflowId);
		$chatUnread = $this->getChatUnread($workflowId, $userIds);

		foreach ($userIds as $userId)
		{
			CommentPush::pushCounter(
				$workflowId,
				$userId,
				new UserCounter(
					$all,
					($chatUnread[$userId] ?? 0) + ($legacyUnread[$userId] ?? 0),
					$badges[$userId] ?? WorkflowUserCounters::getCommentUnread($userId),
				),
			);
		}
	}

	/**
	 * Counts the counters of the participants of the process anew and pushes them. The chat of the process
	 * keeps the unread of every member of it, so a message changes the numbers of everyone taking part and
	 * not only of those the unread is addressed to.
	 *
	 * The badges of the participants are counted for the whole list at once and handed to the push, which
	 * used to count the very same numbers a second time. Each badge is written by the single user path of
	 * {@see WorkflowUserCounters::setComment()}: the module builds no SQL of its own for b_user_counter.
	 *
	 * Called after im has counted what changed - a sent comment by the deferred work of the module
	 * ({@see \Bitrix\Bizproc\Integration\Im\CommentCounterJob}), a deletion by the handler of it - so the
	 * numbers are the ones im answers, with nothing added by hand.
	 *
	 * @param array<int, int> $touchUserIds
	 */
	public function updateCounters(string $workflowId, array $touchUserIds): void
	{
		self::dropPrimedUnreadCounters();

		$userIds = $this->getCounterAudience($workflowId);

		$badges = WorkflowUserCounters::getCommentUnreadForUsers($userIds);
		$this->writeBadges($badges);

		$this->pushCountersToUsers($workflowId, $userIds, $badges);

		WorkflowUserTable::touchWorkflowUsers($workflowId, $touchUserIds);
	}

	/**
	 * The badges of the participants, written as numbers counted anew. A write of such a number carries the
	 * reading it was counted from, so a comment counted between that reading and the write is lost from the
	 * badge until the nearest alignment - the next counting of any process of the user, a reading or the
	 * sync() the list of processes runs when it is opened. Every path writes the badge this way: a sent
	 * comment is counted after im has counted it, and deletion and reading name no delta at all.
	 *
	 * @param array<int, int> $badges user => what they have not read, counted anew
	 */
	private function writeBadges(array $badges): void
	{
		WorkflowUserCounters::setCommentForUsers($badges);
	}

	/**
	 * The reading of the discussion, counted and pushed for the reader alone. Reading changes what one
	 * person has not read and nothing of the discussion itself - the total is the same for everyone and the
	 * unread of the others is where it was - so the participants who did not read are neither counted anew
	 * nor pushed to.
	 *
	 * The badge is written as a number counted anew and not as a delta, because reading names no delta: by
	 * the time the module hears of it im has already taken the rows of the unread away, so how much was
	 * cleared can no longer be asked. What that costs is one window: a comment written into another chat of
	 * a process for this same reader between the count on the line above and the write on the line below
	 * raises the badge by one, and the write, carrying a number counted before that raise, drops it again.
	 * The badge is then short by that one comment until the nearest alignment - the next reading, a
	 * deletion, or the sync() the list of processes runs when it is opened. The window is narrow but it is
	 * not the single deliberate act deletion is: the messenger signals a batch of reading every 300 ms while
	 * the reader scrolls, and every batch that viewed something counts the badge here, the way tasks counts
	 * the counters of a reader on each batch. A batch that viewed nothing is dropped before it gets here
	 * ({@see CommentEventHandler::onAfterReadMessages()}), so scrolling a chat already read counts nothing.
	 *
	 * The time of the row of the reader is moved only by a reading that leaves nothing unread
	 * (`$moveRow`): it orders the list of processes and tells a forgotten process, and a batch that leaves
	 * unread behind is no activity of the process. Such a batch still has the row of the reader redrawn by
	 * a push, so the column of comments of an open list follows the badge.
	 */
	public function updateReaderCounters(string $workflowId, int $readerId, bool $moveRow = true): void
	{
		if ($workflowId === '' || $readerId <= 0)
		{
			return;
		}

		self::dropPrimedUnreadCounters();

		$badge = WorkflowUserCounters::getCommentUnread($readerId);
		(new WorkflowUserCounters($readerId))->setComment($badge);

		$this->pushCountersToUsers($workflowId, [$readerId], [$readerId => $badge]);

		if ($moveRow)
		{
			WorkflowUserTable::touchWorkflowUsers($workflowId, [$readerId]);
		}
		else
		{
			WorkflowPush::pushUpdated($workflowId, [$readerId]);
		}
	}

	/**
	 * All the comments of the process: the messages of its chat plus the posts of the topic it was
	 * discussed in before the move. A process without a chat, and a portal the chat is switched off on,
	 * count by the topic alone.
	 *
	 * The system messages of the chat - the invitation to the accumulated comments among them - are written
	 * by nobody and are no comments; a message of a call carries its initiator as the author and is counted.
	 */
	public function getCommentCount(string $workflowId): int
	{
		$chatId = (new WorkflowChatService())->getChatId($workflowId);
		$inChat = $chatId ? $this->getChatCommentCount($chatId) : 0;

		return $inChat + (new WorkflowLegacyCommentService())->getLegacyCommentCount($workflowId);
	}

	private function getChatCommentCount(int $chatId): int
	{
		$systemMessages = MessageTable::getCount(['=CHAT_ID' => $chatId, '=AUTHOR_ID' => 0]);

		return max(0, ImChat::getInstance($chatId)->getMessageCount() - $systemMessages);
	}

	/**
	 * What the user has not read of the discussion of the process: the chat of it plus the old remainder.
	 */
	public function getUnreadCount(string $workflowId, int $userId): int
	{
		if (isset(self::$primedUnreadCounters[$userId][$workflowId]))
		{
			return self::$primedUnreadCounters[$userId][$workflowId];
		}

		$chatUnread = $this->getChatUnread($workflowId, [$userId])[$userId] ?? 0;

		return $chatUnread + ($this->getLegacyUnread($workflowId, $userId)[$userId] ?? 0);
	}

	/**
	 * What the user has not read of every process of a page: the same answer as {@see getUnreadCount()},
	 * counted by the page instead of by the row. The chats of the page are taken in one query, the
	 * remainder of the old storage in one, and the unread of the chats in the two im pages it with - so a
	 * page of a hundred rows costs what a page of five does. A process that carries nothing is in the
	 * answer all the same, with a zero.
	 *
	 * @param string[] $workflowIds
	 * @return array<string, int> process => unread of the user
	 */
	public function getUnreadCounters(array $workflowIds, int $userId): array
	{
		$workflowIds = self::normalizeWorkflowIds($workflowIds);
		if (!$workflowIds || $userId <= 0)
		{
			return [];
		}

		$legacyUnread = $this->getLegacyUnreadByWorkflows($workflowIds, $userId);
		$chatUnread = $this->getChatUnreadByWorkflows($workflowIds, $userId);

		$counters = [];
		foreach ($workflowIds as $workflowId)
		{
			$counters[$workflowId] = ($chatUnread[$workflowId] ?? 0) + ($legacyUnread[$workflowId][$userId] ?? 0);
		}

		return $counters;
	}

	/**
	 * Counts the unread of a page of processes ahead of its rows and keeps it for the request: the badge of
	 * a row then costs no query of its own, and the consumers that ask about one process at a time keep
	 * asking the way they always have. Whatever writes drops what is kept
	 * {@see dropPrimedUnreadCounters()}.
	 *
	 * @param string[] $workflowIds
	 */
	public function primeUnreadCounters(array $workflowIds, int $userId): void
	{
		foreach ($this->getUnreadCounters($workflowIds, $userId) as $workflowId => $counter)
		{
			self::$primedUnreadCounters[$userId][$workflowId] = $counter;
		}
	}

	/**
	 * The map of a page holds what was true when the page was counted, and a comment written in the same
	 * request makes it stale - the badge would keep showing the number of before that comment. So every
	 * path that writes comes through here: the counters counted anew and the mark of reading.
	 */
	private static function dropPrimedUnreadCounters(): void
	{
		self::$primedUnreadCounters = [];
	}

	/**
	 * What the user has not read in the chat of the process alone, the old remainder left out: the question
	 * a session of reading the chat answers, and one a row of the frozen storage must not keep open.
	 */
	public function getChatUnreadCount(string $workflowId, int $userId): int
	{
		return $this->getChatUnread($workflowId, [$userId])[$userId] ?? 0;
	}

	/**
	 * What the signal of a comment carries for the subscriber: the answer about whatever user it asks
	 * about, counted when the question is put.
	 */
	public function getCommentInfo(string $workflowId): WorkflowCommentInfo
	{
		return new WorkflowCommentInfo($workflowId);
	}

	/**
	 * @param array<int, int> $userIds
	 * @return array<int, int> user => unread of the chat of the process
	 */
	private function getChatUnread(string $workflowId, array $userIds): array
	{
		$chatId = (new WorkflowChatService())->getChatId($workflowId);
		if (!$chatId || !$userIds)
		{
			return [];
		}

		$counters = $this->getCountersProvider()
			->getForUsers($chatId, array_values($userIds))
			->getRaw()
		;

		$unread = [];
		foreach ($counters as $userId => $counter)
		{
			$unread[(int)$userId] = (int)$counter;
		}

		return $unread;
	}

	/**
	 * What the user has not read in the chats of a page of processes, the old remainder left out. im pages
	 * the question itself - the chats it has counters for are taken in two queries and kept for the
	 * request - and the module only has to tell it which chats to ask about.
	 *
	 * @param list<string> $workflowIds
	 * @return array<string, int> process => unread of the user in the chat of it
	 */
	private function getChatUnreadByWorkflows(array $workflowIds, int $userId): array
	{
		if (!WorkflowChatFeature::isAvailable())
		{
			return [];
		}

		$chatIds = WorkflowChatTable::getChatIdsByWorkflowIds($workflowIds);
		if (!$chatIds)
		{
			return [];
		}

		$counters = $this->getCountersProvider()
			->getForUserByChatIds($userId, array_values(array_unique($chatIds)))
			->getRaw()
		;

		$unread = [];
		foreach ($chatIds as $workflowId => $chatId)
		{
			$unread[(string)$workflowId] = (int)($counters[$chatId] ?? 0);
		}

		return $unread;
	}

	/**
	 * The rows of the frozen storage of the unread: what a user had not read of the process by the time the
	 * discussion moved to the chat.
	 *
	 * @param int|null $userId the only user whose rows are read; null reads the rows of every user
	 * @return array<int, int> user => unread left in the old storage
	 */
	private function getLegacyUnread(string $workflowId, ?int $userId = null): array
	{
		return $this->getLegacyUnreadByWorkflows([$workflowId], $userId)[$workflowId] ?? [];
	}

	/**
	 * The same rows for a whole page, taken in one query.
	 *
	 * @param list<string> $workflowIds
	 * @param int|null $userId the only user whose rows are read; null reads the rows of every user
	 * @return array<string, array<int, int>> process => (user => unread left in the old storage)
	 */
	private function getLegacyUnreadByWorkflows(array $workflowIds, ?int $userId = null): array
	{
		$workflowIds = self::normalizeWorkflowIds($workflowIds);
		if (!$workflowIds)
		{
			return [];
		}

		$query = WorkflowUserCommentTable::query()
			->setSelect(['WORKFLOW_ID', 'USER_ID', 'UNREAD_CNT'])
			->whereIn('WORKFLOW_ID', $workflowIds)
		;
		if ($userId !== null)
		{
			$query->where('USER_ID', $userId);
		}

		$rows = $query->fetchAll();

		$unread = [];
		foreach ($rows as $row)
		{
			$unread[(string)$row['WORKFLOW_ID']][(int)$row['USER_ID']] = (int)$row['UNREAD_CNT'];
		}

		return $unread;
	}

	/**
	 * @param string[] $workflowIds
	 * @return list<string>
	 */
	private static function normalizeWorkflowIds(array $workflowIds): array
	{
		$workflowIds = array_map('strval', $workflowIds);

		return array_values(array_unique(array_filter($workflowIds, static fn($id) => $id !== '')));
	}

	private function incrementUsersCounters(array $userIds): void
	{
		foreach ($userIds as $userId)
		{
			$userCounters = new WorkflowUserCounters($userId);
			$userCounters->incrementComment();
		}
	}

	private function decrementUsersCounters(array $userIds): void
	{
		foreach ($userIds as $userId)
		{
			$userCounters = new WorkflowUserCounters($userId);
			$userCounters->decrementComment();
		}
	}

	/**
	 * The way out for a document whose module subscribes to nothing: the provider of the document hears the
	 * signal by the same name. Called from the handlers of the events of the chat as well, which is why it
	 * is not private.
	 */
	public function callDocumentServiceFallback(string $method, string $workflowId, int $userId): void
	{
		if ($this->hasCrmCommentHandler())
		{
			return;
		}

		$documentId = \CBPStateService::getStateDocumentId($workflowId);
		if (!$documentId)
		{
			return;
		}

		$this->getDocumentService()->$method($documentId, $workflowId, $userId);
	}

	//temporary method to avoid dependency on crm module
	protected function hasCrmCommentHandler(): bool
	{
		return (
			Loader::includeModule('crm')
			&& method_exists(\Bitrix\Crm\Integration\BizProc\EventHandler::class, 'onWorkflowCommentAdded')
		);
	}

	protected function getDocumentService(): \CBPDocumentService
	{
		return \CBPRuntime::getRuntime()->getDocumentService();
	}
}
