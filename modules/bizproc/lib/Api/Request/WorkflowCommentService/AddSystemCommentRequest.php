<?php

namespace Bitrix\Bizproc\Api\Request\WorkflowCommentService;

/**
 * @deprecated The request of a method that is not coming back: see
 * \Bitrix\Bizproc\Api\Service\WorkflowCommentService::addSystemComment().
 */
final class AddSystemCommentRequest
{
	public function __construct(
		public /*readonly*/ string $workflowId,
		public /*readonly*/ int $authorId,
		public /*readonly*/ string $message,
	) {}
}
