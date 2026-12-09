<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\UI;

use Bitrix\Bizproc\Api\Service\WorkflowChatService;
use Bitrix\Bizproc\Api\Service\WorkflowCommentService;
use Bitrix\Bizproc\Api\Service\WorkflowLegacyCommentService;
use Bitrix\Im\V2\Chat as ImChat;

/**
 * The discussion of a process as the card of a task and the mobile screen receive it: where to open it,
 * whether the process carries anything from the days of the forum and the two numbers shown beside it.
 *
 * Building the payload creates nothing: a process nobody has written about answers with an empty chat, and
 * the chat appears on the first reading of the discussion, by the action of the module.
 */
final class WorkflowChatView implements \JsonSerializable
{
	private ?int $chatId = null;
	private ?bool $hasLegacyComments = null;
	private bool $isVisible = true;

	public function __construct(
		private readonly string $workflowId,
		private readonly int $userId,
	)
	{
	}

	/**
	 * The discussion as a user the rule of it refuses receives it: the shape the screens read stays whole and
	 * tells them nothing - no chat to open, no history of the old storage and no numbers. The screens meet
	 * the same answer from a process nobody has written about yet, so there is nothing new for them to learn.
	 */
	public static function hidden(): self
	{
		$view = new self('', 0);
		$view->isVisible = false;
		$view->chatId = null;
		$view->hasLegacyComments = false;

		return $view;
	}

	public function toArray(): array
	{
		return $this->jsonSerialize();
	}

	/**
	 * Where the discussion is held, or null while nobody has written about the process. Asked apart from the
	 * whole payload by the screens that mount the chat and show the numbers beside it from elsewhere - the
	 * two counters cost the chat, im and the topic of the forum, and nothing reads them there.
	 */
	public function getChatId(): ?int
	{
		if (!$this->isVisible)
		{
			return null;
		}

		return $this->chatId ??= (new WorkflowChatService())->getChatId($this->workflowId);
	}

	public function hasLegacyComments(): bool
	{
		if (!$this->isVisible)
		{
			return false;
		}

		return $this->hasLegacyComments ??= (new WorkflowLegacyCommentService())->hasLegacyComments($this->workflowId);
	}

	/**
	 * @return array{
	 *     chatId: int|null,
	 *     dialogId: string|null,
	 *     hasLegacyComments: bool,
	 *     counter: array{all: int, new: int},
	 * }
	 */
	public function jsonSerialize(): array
	{
		if (!$this->isVisible)
		{
			return [
				'chatId' => null,
				'dialogId' => null,
				'hasLegacyComments' => false,
				'counter' => ['all' => 0, 'new' => 0],
			];
		}

		$chatId = $this->getChatId();
		$commentService = new WorkflowCommentService();

		return [
			'chatId' => $chatId,
			'dialogId' => $chatId ? (string)ImChat::getInstance($chatId)->getDialogId() : null,
			'hasLegacyComments' => $this->hasLegacyComments(),
			'counter' => [
				'all' => $commentService->getCommentCount($this->workflowId),
				'new' => $commentService->getUnreadCount($this->workflowId, $this->userId),
			],
		];
	}
}
