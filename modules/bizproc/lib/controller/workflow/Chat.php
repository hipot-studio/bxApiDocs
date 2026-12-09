<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Controller\Workflow;

use Bitrix\Bizproc;
use Bitrix\Bizproc\Api\Service\WorkflowAccessService;
use Bitrix\Bizproc\Api\Service\WorkflowChatService;
use Bitrix\Bizproc\Integration\Im;
use Bitrix\Im\V2\Chat as ImChat;

/**
 * The single door to the discussion of a process: the card of a task and the mobile both open the chat
 * through this action.
 *
 * Reading the discussion creates the chat when there is none yet, so access is asked about by the very rule
 * the chat itself is joined by - a participant of the process, its starter, an administrator of the portal,
 * the one who may read the element the process runs over - and not by a softer one: an action that creates a
 * chat for whoever asks would let a stranger into it by the auto-join of im.
 */
class Chat extends Bizproc\Controller\Base
{
	/**
	 * @return array{chatId: int, dialogId: string}|null
	 */
	public function getAction(string $workflowId, bool $createIfNotExists = true): ?array
	{
		$userId = (int)($this->getCurrentUser()?->getId());

		if (!Im\Chat::hasAccess($workflowId, $userId))
		{
			$this->addError(WorkflowAccessService::getViewAccessDeniedError());

			return null;
		}

		$service = new WorkflowChatService();

		if (!$createIfNotExists)
		{
			return $this->presentChat($service->getChatId($workflowId));
		}

		$response = $service->getOrCreateChat($workflowId);
		if (!$response->isSuccess())
		{
			$this->addErrors($response->getErrors());

			return null;
		}

		return $this->presentChat($response->getChatId());
	}

	/**
	 * @return array{chatId: int, dialogId: string}|null
	 */
	private function presentChat(?int $chatId): ?array
	{
		if (!$chatId)
		{
			return null;
		}

		$dialogId = ImChat::getInstance($chatId)->getDialogId();

		return [
			'chatId' => $chatId,
			'dialogId' => (string)$dialogId,
		];
	}
}
