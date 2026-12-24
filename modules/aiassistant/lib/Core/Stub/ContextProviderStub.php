<?php

namespace Bitrix\AiAssistant\Core\Stub;

class ContextProviderStub
{

	public function __construct()
	{

	}

	public function getContextForRequest(int $userId, int $chatId, ?array $location = null): array
	{
		$context['user'] = [];
		$context['portal'] = [];
		$context['user_profile'] = [];
		$context['chat_history'] = [];

		return $context;
	}
}