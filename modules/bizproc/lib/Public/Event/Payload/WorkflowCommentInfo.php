<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Event\Payload;

use Bitrix\Bizproc\Api\Service\WorkflowChatService;
use Bitrix\Bizproc\Api\Service\WorkflowCommentService;
use Bitrix\Bizproc\Workflow\Entity\WorkflowUserCommentTable;
use Bitrix\Im\V2\Chat as ImChat;
use Bitrix\Im\V2\Message as ImMessage;
use Bitrix\Main\Type\DateTime;

/**
 * What the discussion of a process holds for a named user: how much of it they have not read and when its
 * last comment was written.
 *
 * The signal of a comment carries this instead of the row of b_bp_workflow_user_comment the subscriber
 * used to read by itself. The subscriber asks about a user the signal does not name - the timeline of crm
 * asks about the one responsible for the element, who is neither the author of the comment nor the reader
 * - and the storage that used to answer is frozen.
 *
 * The numbers are counted when asked for, and counted the same way for a message of the chat of the
 * process and for a comment of the feed of news, so the subscriber hears the same answer whichever of the
 * two ways the comment was written.
 */
final class WorkflowCommentInfo
{
	/** @var array<int, array|null> */
	private array $legacyRows = [];

	private bool $chatLookedUp = false;
	private ?int $chatId = null;

	private bool $lastChatCommentLookedUp = false;
	private ?DateTime $lastChatCommentAt = null;

	public function __construct(private readonly string $workflowId)
	{
	}

	public function getWorkflowId(): string
	{
		return $this->workflowId;
	}

	/**
	 * How much of the discussion the user has not read: the unread of the chat of the process plus what the
	 * frozen storage still holds for them.
	 *
	 * null means the user has nothing to do with the discussion - neither a relation to the chat nor an
	 * inherited row - and takes the place of the answer "there is no row in the table for this user".
	 */
	public function getUnreadCount(int $userId): ?int
	{
		if (!$this->takesPartInDiscussion($userId))
		{
			return null;
		}

		return (new WorkflowCommentService())->getUnreadCount($this->workflowId, $userId);
	}

	/**
	 * When the discussion was last written in, as far as this user is concerned: the later of the last
	 * message of the chat and the MODIFIED of their inherited row. Takes the place of the MODIFIED the
	 * subscriber used to read off that row.
	 */
	public function getLastCommentAt(int $userId): ?DateTime
	{
		if (!$this->takesPartInDiscussion($userId))
		{
			return null;
		}

		$inChat = $this->getLastChatCommentAt();
		$inLegacy = $this->getLegacyRow($userId)['MODIFIED'] ?? null;

		if ($inChat === null || $inLegacy === null)
		{
			return $inChat ?? $inLegacy;
		}

		return $inChat->getTimestamp() >= $inLegacy->getTimestamp() ? $inChat : $inLegacy;
	}

	private function takesPartInDiscussion(int $userId): bool
	{
		return $this->hasChatRelation($userId) || $this->getLegacyRow($userId) !== null;
	}

	/**
	 * Relations and not members of the chat: a member im hides from the list of chats keeps the relation,
	 * and the discussion still holds their unread.
	 */
	private function hasChatRelation(int $userId): bool
	{
		$chatId = $this->getChatId();
		if ($chatId === null || $userId <= 0)
		{
			return false;
		}

		return ImChat::getInstance($chatId)->getRelationsByUserIds([$userId])->count() > 0;
	}

	private function getLastChatCommentAt(): ?DateTime
	{
		if ($this->lastChatCommentLookedUp)
		{
			return $this->lastChatCommentAt;
		}

		$this->lastChatCommentLookedUp = true;

		$chatId = $this->getChatId();
		if ($chatId === null)
		{
			return null;
		}

		$lastMessageId = (int)ImChat::getInstance($chatId)->getLastMessageId();
		if ($lastMessageId > 0)
		{
			$this->lastChatCommentAt = (new ImMessage($lastMessageId))->getDateCreate();
		}

		return $this->lastChatCommentAt;
	}

	private function getLegacyRow(int $userId): ?array
	{
		if (!array_key_exists($userId, $this->legacyRows))
		{
			$row = WorkflowUserCommentTable::query()
				->setSelect(['UNREAD_CNT', 'MODIFIED'])
				->where('WORKFLOW_ID', $this->workflowId)
				->where('USER_ID', $userId)
				->fetch()
			;

			$this->legacyRows[$userId] = $row ?: null;
		}

		return $this->legacyRows[$userId];
	}

	private function getChatId(): ?int
	{
		if (!$this->chatLookedUp)
		{
			$this->chatLookedUp = true;
			$this->chatId = (new WorkflowChatService())->getChatId($this->workflowId);
		}

		return $this->chatId;
	}
}
