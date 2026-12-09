<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\Im;

use Bitrix\Bizproc\Workflow\Entity\WorkflowChatTable;
use Bitrix\Im\V2\Chat as ImChat;
use Bitrix\Im\V2\Relation\AddUsersConfig;
use Bitrix\Im\V2\Relation\DeleteUserConfig;
use Bitrix\Main\Application;

/**
 * Keeps the members of the chat of a process following the participants of the process.
 *
 * The change of participants is written by WorkflowUserTable, and the chat is brought in line with it right
 * after: a new performer gets the discussion that is already going, and one who left the process stops
 * seeing it.
 *
 * Leaving the process is not the same as losing the right to read it. A performer the rule of the discussion
 * still lets in - by the element of the document they may read, or by being an administrator of the portal -
 * keeps the history of what was written, so their chat is only hidden; a performer the discussion is closed
 * to is taken out of the chat, because the auto-join of im would otherwise hand them the discussion back.
 * The starter of the process is held in the chat either way: a running process writes them no row of its
 * own, and the discussion belongs to them until the process is gone.
 *
 * A process whose discussion has not started yet has no chat, and no change of participants brings one: the
 * chat appears on the first reading of the discussion and nowhere else.
 */
final class ChatMemberSync
{
	/**
	 * @param int[] $added participants written to the process
	 * @param int[] $updated participants whose row changed; the chat does not care what changed in it
	 * @param int[] $removed participants the process no longer keeps a row for
	 */
	public static function apply(string $workflowId, array $added, array $updated, array $removed): void
	{
		// The chat follows a step of the process - its completion, the removal of its tasks, a delegation -
		// and a failure of im or of its tables must not take that step down with it.
		try
		{
			self::syncMembers($workflowId, $added, $removed);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
	}

	/**
	 * @param int[] $added
	 * @param int[] $removed
	 */
	private static function syncMembers(string $workflowId, array $added, array $removed): void
	{
		if ($workflowId === '' || !WorkflowChatFeature::isAvailable())
		{
			return;
		}

		$added = self::normalize($added);
		$removed = self::normalize($removed);
		if (!$added && !$removed)
		{
			return;
		}

		$chatId = WorkflowChatTable::getChatIdByWorkflowId($workflowId);
		if (!$chatId)
		{
			return;
		}

		$chat = ImChat::getInstance($chatId);
		if (!$chat->getChatId())
		{
			return;
		}

		if ($added)
		{
			ChatMembershipWriteScope::run(
				$chatId,
				static fn() => $chat->addUsers($added, new AddUsersConfig(hideHistory: false, withMessage: false)),
			);
		}

		self::removeMembers($chat, $workflowId, $removed);
	}

	/**
	 * @param int[] $removed
	 */
	private static function removeMembers(ImChat $chat, string $workflowId, array $removed): void
	{
		if (!$removed)
		{
			return;
		}

		$starterId = Chat::getStarterId($workflowId);
		$removed = array_values(array_diff($removed, [$starterId]));
		if (!$removed)
		{
			return;
		}

		// The rule is asked of the whole list at once: everyone here has just lost their row of
		// participation, so every one of them walks the rule to its end, and asked one at a time they would
		// each read the process anew - who started it, what it runs over and the rights on its element.
		$keepHistory = array_flip(Chat::filterUsersWithAccess($workflowId, $removed));

		foreach ($removed as $userId)
		{
			if (isset($keepHistory[$userId]))
			{
				$chat->hideUser($userId);
			}
			else
			{
				$chat->deleteUser($userId, new DeleteUserConfig(withMessage: false, withNotification: false));
			}
		}
	}

	/**
	 * @param int[] $userIds
	 * @return list<int>
	 */
	private static function normalize(array $userIds): array
	{
		$normalized = array_filter(array_map('intval', $userIds), static fn(int $userId) => $userId > 0);

		return array_values(array_unique($normalized));
	}
}
