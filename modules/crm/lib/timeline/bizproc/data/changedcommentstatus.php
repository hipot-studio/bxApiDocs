<?php

namespace Bitrix\Crm\Timeline\Bizproc\Data;

use Bitrix\Bizproc\Public\Event\Payload\WorkflowCommentInfo;
use Bitrix\Crm\Timeline\Bizproc\Dto\CommentStatusChangedDto;

final class ChangedCommentStatus
{
	public readonly Workflow $workflow;
	public readonly array $documentId;
	public readonly int $authorId;

	/** What the signal tells about the discussion; null when it came from a module that does not tell yet. */
	public readonly ?WorkflowCommentInfo $commentInfo;

	private function __construct(
		Workflow $workflow,
		array $documentId,
		int $authorId,
		?WorkflowCommentInfo $commentInfo
	)
	{
		$this->workflow = $workflow;
		$this->documentId = $documentId;
		$this->authorId = $authorId;
		$this->commentInfo = $commentInfo;
	}

	public static function createFromRequest(CommentStatusChangedDto $request): ?self
	{
		if (empty($request->workflowId) || empty($request->documentId) || empty($request->authorId))
		{
			return null;
		}

		$workflow = new Workflow($request->workflowId);

		return new self($workflow, $request->documentId, $request->authorId, $request->commentInfo);
	}
}
