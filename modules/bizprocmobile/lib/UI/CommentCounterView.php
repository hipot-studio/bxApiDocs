<?php

namespace Bitrix\BizprocMobile\UI;

use Bitrix\Bizproc\Api\Service\WorkflowCommentService;

/**
 * The two numbers the floating button of comments shows. The shape is the one the button and its PULL
 * handler have always read; where the numbers come from is decided by bizproc, which counts the chat of the
 * process and whatever the old storage still holds in one place - and, on a portal the feature has not
 * reached, counts by the old storage alone.
 */
class CommentCounterView implements \JsonSerializable
{
	private string $workflowId;
	private int $userId;
	private bool $isVisible = true;

	public function __construct(string $workflowId, int $userId)
	{
		$this->workflowId = $workflowId;
		$this->userId = $userId;
	}

	/**
	 * The numbers of a discussion the user may not take part in: the shape the button reads stays the same
	 * and says nothing - neither how much the process was discussed nor how much of it the user has not read.
	 */
	public static function hidden(): self
	{
		$view = new self('', 0);
		$view->isVisible = false;

		return $view;
	}

	public function jsonSerialize(): array
	{
		if (!$this->isVisible)
		{
			return ['new' => 0, 'all' => 0];
		}

		$comments = new WorkflowCommentService();

		return [
			'new' => $comments->getUnreadCount($this->workflowId, $this->userId),
			'all' => $comments->getCommentCount($this->workflowId),
		];
	}
}
