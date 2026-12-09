<?php

namespace Bitrix\Bizproc\Integration\Push;

final class CommentPush extends BasePush
{
	protected static function getCommand(): string
	{
		return 'comment';
	}

	public static function pushCounter(mixed $workflowId, int $userId, Dto\UserCounter $counter): void
	{
		$command = static::getCommand();

		$push = new PushWorker();
		$push->sendLast(
			"{$command}-{$workflowId}-{$userId}",
			$command,
			[
				'workflowId' => $workflowId,
				'counter' => (array)$counter
			],
			[$userId],
		);
	}

	/**
	 * The discussions of processes read wholesale - every chat of the user, or a folder of them - told to the
	 * reader with the badge counted anew. No process is named: im tells which chats were read and not which
	 * of them carried something, so the screens reread what they show themselves.
	 */
	public static function pushCommentsViewed(int $userId, int $allUnread): void
	{
		$push = new PushWorker();
		$push->sendLast(
			"commentsViewed-{$userId}",
			'commentsViewed',
			['counter' => ['allUnread' => $allUnread]],
			[$userId],
		);
	}
}
