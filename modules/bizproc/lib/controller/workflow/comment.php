<?php

namespace Bitrix\Bizproc\Controller\Workflow;

use Bitrix\Bizproc;
use Bitrix\Bizproc\Api\Request\WorkflowCommentService\MarkAsReadRequest;
use Bitrix\Bizproc\Api\Service\WorkflowCommentService;
use Bitrix\Bizproc\Integration\Im\Chat;
use Bitrix\Main\Error;

class Comment extends Bizproc\Controller\Base
{
	/**
	 * @param string $workflowId
	 * @param int $userId
	 * @param string $chatIncluded 'N' when only the comments accumulated in the forum were read; a string and
	 * not a bool because BX.ajax sends false as 'false', which would bind as true.
	 * @return bool|null
	 */
	public function markAsReadAction(string $workflowId, int $userId, string $chatIncluded = 'Y'): ?bool
	{
		$currentUserId = (int)($this->getCurrentUser()?->getId());

		// Reading is done for oneself and only in a discussion one may take part in: the method reaches the
		// chat of the process and tells its members about the reading, so a process of a stranger must not
		// be touched by an identifier picked at random.
		if ($currentUserId !== $userId || !Chat::hasAccess($workflowId, $currentUserId))
		{
			$this->addError(new Error('access denied'));

			return null;
		}

		$service = new WorkflowCommentService();
		$service->markAsRead(new MarkAsReadRequest($workflowId, $userId, chatIncluded: $chatIncluded !== 'N'));

		return true;
	}
}
