<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\Im\EventHandler;

use Bitrix\Bizproc\Api\Service\WorkflowCommentService;
use Bitrix\Bizproc\Integration\Im\CommentCounterJob;
use Bitrix\Bizproc\Integration\Im\WorkflowChatFeature;
use Bitrix\Bizproc\Internal\Event\WorkflowCommentEvent;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Im\V2\Chat\ExternalChat\Event\AfterDeleteMessagesEvent;
use Bitrix\Im\V2\Chat\ExternalChat\Event\AfterReadAllMessagesEvent;
use Bitrix\Im\V2\Chat\ExternalChat\Event\AfterReadMessagesEvent;
use Bitrix\Im\V2\Chat\ExternalChat\Event\AfterSendMessageEvent;
use Bitrix\Im\V2\Chat\ExternalChat\Event\ChatEvent;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\Message\Event\AfterReadAllChatsEvent;
use Bitrix\Im\V2\Message\Event\AfterReadChatsByTypeBatchEvent;
use Bitrix\Im\V2\Message\Params;
use Bitrix\Main\Diag\LoggerFactory;

/**
 * What happens in the chat of a process, told to the subscribers of the module in the words they have
 * always heard: onWorkflowCommentAdded, onWorkflowCommentDeleted and onWorkflowAllCommentViewed with a
 * process and a user. The timeline of crm and the providers of documents keep reading the discussion the
 * way they did while it lived in the forum.
 *
 * Both of the old ways of saying nothing are kept, because they cost one query each and the subscriber is
 * somebody else's: a process the portal carries no state row for raises no signal, and neither does one the
 * unread of a comment is addressed to nobody in. A third one is added for reading alone
 * ({@see clearedTheLastUnread}). All three are silences of the signal and of nothing else - the counters
 * of the discussion are moved whenever it changes.
 *
 * Every signal carries the info of the discussion, which answers about whatever user the subscriber asks
 * about - not about the author or the reader the signal itself names.
 */
final class CommentEventHandler
{
	/** Messages im writes on its own behalf under the name of a user: a call started, ended or missed. */
	private const SERVICE_COMPONENT_IDS = ['CallMessage'];

	private const LOGGER_ID = 'bizproc.workflow.chat';

	public static function onAfterSendMessage(AfterSendMessageEvent $event): void
	{
		$message = $event->getMessage();
		$authorId = $message->getAuthorId();
		if ($message->isSystem() || $authorId <= 0 || self::isServiceMessage($message))
		{
			return;
		}

		$workflowId = self::resolveWorkflowId($event);
		if ($workflowId === '')
		{
			return;
		}

		// im tells about the message before it counts it, so the signal and the counters wait for the next
		// round of the background jobs, by which time the unread and the number of messages are written.
		CommentCounterJob::addComment(
			$workflowId,
			(int)$message->getMessageId(),
			$authorId,
			$message->getMentionedUserIds(),
		);
	}

	/**
	 * A batch of deletion is one change of the counters, however many comments it takes out: the badges of
	 * the participants after the batch are the same whichever of its messages they are counted for, and the
	 * push would carry those very numbers again for every one of them. The subscribers go on hearing of
	 * every comment taken out - one signal per comment is what they have always heard - and the counting
	 * comes once, after the batch.
	 */
	public static function onAfterDeleteMessages(AfterDeleteMessagesEvent $event): void
	{
		$workflowId = self::resolveWorkflowId($event);
		if ($workflowId === '')
		{
			return;
		}

		$service = new WorkflowCommentService();
		$touchUserIds = [];
		$deletedComments = 0;

		foreach ($event->getMessages() as $message)
		{
			$authorId = $message->getAuthorId();
			if ($message->isSystem() || $authorId <= 0)
			{
				continue;
			}

			++$deletedComments;

			$recipients = self::announceComment(
				$service,
				$workflowId,
				WorkflowCommentEvent::EVENT_COMMENT_DELETED,
				'onWorkflowCommentDeleted',
				$authorId,
			);

			foreach ($recipients as $userId)
			{
				$touchUserIds[$userId] = $userId;
			}
		}

		if ($deletedComments > 0)
		{
			$service->updateCounters($workflowId, array_values($touchUserIds));
		}
	}

	/**
	 * A batch of reading. One that viewed nothing - the reader scrolls a chat they have already read, and im
	 * hands back an empty collection of viewed messages - changes nothing and is dropped at once: the web
	 * messenger sends a batch every 300 ms while the reader scrolls. Every other batch counts the badge of
	 * the reader anew, the way tasks counts the counters of a reader on each batch, and the signal of reading
	 * goes out only with the batch that cleared the last of the unread ({@see clearedTheLastUnread}) - and
	 * only that batch moves the row of the reader in the list of processes.
	 */
	public static function onAfterReadMessages(AfterReadMessagesEvent $event): void
	{
		if ($event->getMessages()->count() === 0)
		{
			return;
		}

		self::publishViewed($event, $event->getReaderId(), onlyWhenAllRead: true);
	}

	public static function onAfterReadAllMessages(AfterReadAllMessagesEvent $event): void
	{
		self::publishViewed($event, $event->getReaderId());
	}

	/**
	 * Every chat of the user read at once. im takes the unread off all of them without telling the chats
	 * one by one, so the badge of the reader is counted anew and the reader is told the comments are viewed.
	 * The subscribers hear nothing: no process is named, and the signal of reading is about one of them.
	 */
	public static function onAfterReadAllChats(AfterReadAllChatsEvent $event): void
	{
		try
		{
			self::recountReader($event->getUserId());
		}
		catch (\Throwable $exception)
		{
			self::logReadingFailure($exception);
		}
	}

	/**
	 * A folder of chats read at once, the chats of processes among them: the same as reading every chat,
	 * for the batch of the type of the chat of a process.
	 */
	public static function onAfterReadChatsByTypeBatch(AfterReadChatsByTypeBatchEvent $event): void
	{
		try
		{
			if (!$event->getChatIds())
			{
				return;
			}

			self::recountReader($event->getUserId());
		}
		catch (\Throwable $exception)
		{
			self::logReadingFailure($exception);
		}
	}

	/**
	 * One comment of the process told to the subscribers; whom its unread was addressed to is given back,
	 * because that is the set the counters mark as touched. Shared with {@see CommentCounterJob}, which
	 * tells about a sent comment once im has counted it.
	 *
	 * The silence is kept for the signal alone: a process the unread of a comment is addressed to
	 * nobody in tells the subscribers nothing, as it always did. The counters are moved either way -
	 * the badge of a member of the chat follows what they have not read and not whom the process
	 * addresses the unread to, and the comment of the only active performer used to move nothing at all.
	 *
	 * @internal
	 * @param array<int, int> $mentionUserIds
	 * @return list<int>
	 */
	public static function announceComment(
		WorkflowCommentService $service,
		string $workflowId,
		string $eventName,
		string $fallbackMethod,
		int $authorId,
		array $mentionUserIds = [],
	): array
	{
		$recipients = $service->getCommentRecipients($workflowId, $authorId, $mentionUserIds);
		if ($recipients)
		{
			(new WorkflowCommentEvent(
				$eventName,
				$workflowId,
				$authorId,
				$service->getCommentInfo($workflowId),
			))->send();
			$service->callDocumentServiceFallback($fallbackMethod, $workflowId, $authorId);
		}

		return $recipients;
	}

	/**
	 * Whether a batch of reading is worth telling the subscribers about. The signal says the discussion was
	 * read, so a batch that left unread behind keeps quiet, and the signal goes out once, on the batch that
	 * cleared the last of it, the batch that moves the row of the reader as well. The badge of the reader is
	 * counted on every batch all the same.
	 */
	private static function clearedTheLastUnread(
		WorkflowCommentService $service,
		string $workflowId,
		int $readerId,
	): bool
	{
		return $service->getChatUnreadCount($workflowId, $readerId) === 0;
	}

	/**
	 * The reader is not left out of the addressees the way the author of a comment is: the question here is
	 * whether the process addresses the unread of a comment to anyone at all, and a lone participant reading
	 * what the starter of the process wrote used to be heard by the subscribers as well.
	 *
	 * The silence of the signal does not reach the counters, for the reason it does not reach them on the
	 * path of writing: what the reader has not read has changed, whoever the process addresses its unread to.
	 */
	private static function publishViewed(ChatEvent $event, int $readerId, bool $onlyWhenAllRead = false): void
	{
		$workflowId = self::resolveWorkflowId($event);
		if ($workflowId === '' || $readerId <= 0)
		{
			return;
		}

		$service = new WorkflowCommentService();
		$allRead = !$onlyWhenAllRead || self::clearedTheLastUnread($service, $workflowId, $readerId);
		if ($allRead && $service->getCommentRecipients($workflowId))
		{
			(new WorkflowCommentEvent(
				WorkflowCommentEvent::EVENT_ALL_COMMENT_VIEWED,
				$workflowId,
				$readerId,
				$service->getCommentInfo($workflowId),
			))->send();
			$service->callDocumentServiceFallback('onWorkflowAllCommentViewed', $workflowId, $readerId);
		}

		// Reading changes what the reader has not read and nothing of the discussion itself, so the
		// counters of the other participants are neither counted anew nor pushed to them. The row of the
		// reader moves in the list only once the discussion is read through.
		$service->updateReaderCounters($workflowId, $readerId, moveRow: $allRead);
	}

	private static function recountReader(int $userId): void
	{
		if ($userId <= 0 || !WorkflowChatFeature::isOn())
		{
			return;
		}

		// im has taken the unread off by now; the badge waits for the work of the module all the same, so
		// that reading wholesale and writing a comment count the badge the one way.
		CommentCounterJob::recountUsers([$userId], notifyCommentsViewed: true);
	}

	/** Reading is the business of im: a failure of the module is written down and goes no further. */
	private static function logReadingFailure(\Throwable $exception): void
	{
		(new LoggerFactory())->createById(self::LOGGER_ID)?->error(
			'The badge of the reader was not counted anew after reading wholesale: {error}',
			['error' => $exception->getMessage()],
		);
	}

	/**
	 * A message of im about the chat and not a comment of the process, though it carries a user as its
	 * author: the one who added a member (CHAT_JOIN and the other coded messages) or started a call.
	 *
	 * Told apart on sending alone. By the time im reports a deletion it has taken the parameters of the
	 * message away, so a deleted service message is reported as a comment deleted, and the info it carries
	 * is counted anew all the same.
	 */
	private static function isServiceMessage(Message $message): bool
	{
		$params = $message->getParams();
		if ($params->isSet(Params::CODE))
		{
			return true;
		}

		return $params->isSet(Params::COMPONENT_ID)
			&& in_array($params->get(Params::COMPONENT_ID)->getValue(), self::SERVICE_COMPONENT_IDS, true)
		;
	}

	/** The process the chat belongs to, or an empty string when there is no discussion to report about. */
	private static function resolveWorkflowId(ChatEvent $event): string
	{
		if (!WorkflowChatFeature::isOn())
		{
			return '';
		}

		$workflowId = (string)$event->getChat()->getEntityId();

		return ($workflowId !== '' && WorkflowStateTable::exists($workflowId)) ? $workflowId : '';
	}
}
