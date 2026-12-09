<?php

namespace Bitrix\Bizproc\Api\Response\WorkflowChatService;

use Bitrix\Bizproc\Result;

final class GetChatResponse extends Result
{
	public function getChatId(): ?int
	{
		$chatId = $this->data['chatId'] ?? null;

		return is_int($chatId) ? $chatId : null;
	}

	public function setChatId(int $chatId): self
	{
		$this->data['chatId'] = $chatId;

		return $this;
	}
}
