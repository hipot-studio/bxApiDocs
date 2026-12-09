<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Event;

use Bitrix\Bizproc\Public\Event\Payload\WorkflowCommentInfo;
use Bitrix\Main\Event;

class WorkflowCommentEvent extends Event
{
	public const MODULE_ID = 'bizproc';

	public const EVENT_COMMENT_ADDED = 'onWorkflowCommentAdded';
	public const EVENT_COMMENT_DELETED = 'onWorkflowCommentDeleted';
	public const EVENT_ALL_COMMENT_VIEWED = 'onWorkflowAllCommentViewed';

	public const PARAMETER_WORKFLOW_ID = 'workflowId';
	public const PARAMETER_USER_ID = 'userId';
	public const PARAMETER_COMMENT_INFO = 'commentInfo';

	/**
	 * The workflow and the user are what the signal has always carried and they keep their meaning: the
	 * author of the comment, or the one who read the discussion. The info answers about whatever user the
	 * subscriber asks about instead, and null means the signal was published without it.
	 */
	public function __construct(
		string $eventName,
		string $workflowId,
		int $userId,
		?WorkflowCommentInfo $commentInfo = null,
	)
	{
		parent::__construct(
			self::MODULE_ID,
			$eventName,
			[
				self::PARAMETER_WORKFLOW_ID => $workflowId,
				self::PARAMETER_USER_ID => $userId,
				self::PARAMETER_COMMENT_INFO => $commentInfo,
			],
		);
	}

	public function getWorkflowId(): string
	{
		return $this->getParameter(self::PARAMETER_WORKFLOW_ID);
	}

	public function getUserId(): int
	{
		return $this->getParameter(self::PARAMETER_USER_ID);
	}

	public function getCommentInfo(): ?WorkflowCommentInfo
	{
		return $this->getParameter(self::PARAMETER_COMMENT_INFO);
	}
}
