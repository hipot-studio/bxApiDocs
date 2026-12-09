<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\Im;

use Bitrix\Bizproc\Api\Service\WorkflowCommentService;
use Bitrix\Bizproc\Integration\Im\EventHandler\CommentEventHandler;
use Bitrix\Bizproc\Integration\Push\CommentPush;
use Bitrix\Bizproc\Internal\Event\WorkflowCommentEvent;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Bizproc\Workflow\WorkflowUserCounters;
use Bitrix\Main\Application;
use Bitrix\Main\Diag\LoggerFactory;

/**
 * The counting of the discussion of a process that waits for im to finish: the signal of a comment, the
 * counters of its process and the badges of users counted anew.
 *
 * im tells the module about a sent message before it counts it - the handler of the module runs inside the
 * deferred work of im, before the step that writes the unread and the number of messages of the chat. So
 * the handler only puts the comment here, and the work runs as a background job of its own: a job added from
 * a job goes into the next round of the background jobs of the application, by which time im has counted
 * the message. The numbers are then the ones im answers, with nothing added by hand.
 *
 * The queue lives for the request. One job is registered for whatever is queued until it runs, and the
 * mark of it is taken off when it starts, so whatever is queued by the work itself goes into the next round.
 *
 * @phpstan-type Comment array{workflowId: string, messageId: int, authorId: int, mentionedUserIds: array<int, int>}
 */
final class CommentCounterJob
{
	private const LOGGER_ID = 'bizproc.workflow.chat';

	/** @var list<Comment> */
	private static array $comments = [];

	/** @var array<int, bool> user => whether they are told their comments are viewed */
	private static array $users = [];

	private static bool $registered = false;

	/**
	 * @param array<int, int> $mentionedUserIds
	 */
	public static function addComment(string $workflowId, int $messageId, int $authorId, array $mentionedUserIds): void
	{
		self::$comments[] = [
			'workflowId' => $workflowId,
			'messageId' => $messageId,
			'authorId' => $authorId,
			'mentionedUserIds' => $mentionedUserIds,
		];

		self::register();
	}

	/**
	 * The badges of the users counted anew and written as absolute numbers. A user to be told their comments
	 * are viewed gets the badge in the push {@see CommentPush::pushCommentsViewed()} once it is written.
	 *
	 * @param array<int, int> $userIds
	 */
	public static function recountUsers(array $userIds, bool $notifyCommentsViewed = false): void
	{
		$queued = false;
		foreach ($userIds as $userId)
		{
			$userId = (int)$userId;
			if ($userId <= 0)
			{
				continue;
			}

			self::$users[$userId] = (self::$users[$userId] ?? false) || $notifyCommentsViewed;
			$queued = true;
		}

		if ($queued)
		{
			self::register();
		}
	}

	public static function run(): void
	{
		self::$registered = false;

		$comments = self::$comments;
		$users = self::$users;
		self::$comments = [];
		self::$users = [];

		self::runComments($comments);
		self::runRecount($users);
	}

	private static function register(): void
	{
		if (self::$registered)
		{
			return;
		}

		self::$registered = true;
		Application::getInstance()->addBackgroundJob([self::class, 'run'], [], Application::JOB_PRIORITY_LOW);
	}

	/**
	 * Every comment is told to the subscribers, and the counters of a process are counted once for all of
	 * its comments of the round: the numbers after the last of them are the same whichever of them they are
	 * counted for.
	 *
	 * @param list<Comment> $comments
	 */
	private static function runComments(array $comments): void
	{
		if (!$comments)
		{
			return;
		}

		$service = new WorkflowCommentService();

		/** @var array<string, array<int, int>> $touchUserIds process => touched users */
		$touchUserIds = [];
		foreach ($comments as $comment)
		{
			$workflowId = $comment['workflowId'];
			$touchUserIds[$workflowId] ??= [];

			try
			{
				foreach (self::announceComment($service, $comment) as $userId)
				{
					$touchUserIds[$workflowId][$userId] = $userId;
				}
			}
			catch (\Throwable $exception)
			{
				self::log('The comment was not announced', $exception, [
					'workflowId' => $workflowId,
					'messageId' => $comment['messageId'],
				]);
			}
		}

		foreach ($touchUserIds as $workflowId => $userIds)
		{
			try
			{
				$service->updateCounters((string)$workflowId, array_values($userIds));
			}
			catch (\Throwable $exception)
			{
				self::log('The counters of the discussion were not updated', $exception, [
					'workflowId' => $workflowId,
				]);
			}
		}
	}

	/**
	 * The process may be gone by the time the work runs: its signal is then kept back as it would have been
	 * on sending, while the counters of its chat are counted all the same.
	 *
	 * @param Comment $comment
	 * @return list<int>
	 */
	private static function announceComment(WorkflowCommentService $service, array $comment): array
	{
		if (!WorkflowStateTable::exists($comment['workflowId']))
		{
			return [];
		}

		return CommentEventHandler::announceComment(
			$service,
			$comment['workflowId'],
			WorkflowCommentEvent::EVENT_COMMENT_ADDED,
			'onWorkflowCommentAdded',
			$comment['authorId'],
			$comment['mentionedUserIds'],
		);
	}

	/**
	 * @param array<int, bool> $users
	 */
	private static function runRecount(array $users): void
	{
		if (!$users)
		{
			return;
		}

		try
		{
			$badges = WorkflowUserCounters::getCommentUnreadForUsers(array_keys($users));
			WorkflowUserCounters::setCommentForUsers($badges);
		}
		catch (\Throwable $exception)
		{
			self::log('The badges of the users were not counted anew', $exception, [
				'userIds' => implode(',', array_keys($users)),
			]);

			return;
		}

		foreach ($users as $userId => $notifyCommentsViewed)
		{
			if (!$notifyCommentsViewed)
			{
				continue;
			}

			try
			{
				CommentPush::pushCommentsViewed($userId, $badges[$userId] ?? 0);
			}
			catch (\Throwable $exception)
			{
				self::log('The reader was not told the comments are viewed', $exception, ['userId' => $userId]);
			}
		}
	}

	private static function log(string $message, \Throwable $exception, array $context): void
	{
		$placeholders = [];
		foreach (array_keys($context) as $key)
		{
			$placeholders[] = "{$key}={{$key}}";
		}

		(new LoggerFactory())->createById(self::LOGGER_ID)?->error(
			$message . ' for ' . implode(', ', $placeholders) . ': {error}',
			$context + ['error' => $exception->getMessage()],
		);
	}
}
