<?php

namespace Bitrix\Bizproc\Api\Request\WorkflowCommentService;

final class MarkAsReadRequest
{
	/**
	 * @param bool $chatIncluded whether the chat of the process is read along with the accumulated comments.
	 * The two storages are separate everywhere else, and so they are here: a user who only opened the
	 * comments the process accumulated in the forum has not seen a single message of the live discussion,
	 * and reading it for them would take their unread away and tell the chat they have read it.
	 */
	public function __construct(
		public /*readonly*/ string $workflowId,
		public /*readonly*/ int $userId,
		public /*readonly*/ bool $chatIncluded = true,
	) {}
}
