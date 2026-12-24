<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\RemoteMcp\Service\McpSelectionHintService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Request;

class McpHint extends Controller
{
	private McpSelectionHintService $mcpSelectionHintService;

	public function __construct(?Request $request = null)
	{
		parent::__construct($request);
		$this->mcpSelectionHintService = ServiceLocator::getInstance()->get(McpSelectionHintService::class);
	}

	public function sendSelectionHintOnceAction(int $authId, ?string $dialogId = null): array
	{
		$userId = (int)$this->getCurrentUser()?->getId();
		$result = $this->mcpSelectionHintService->sendSelectionHintOnce($authId, $userId, $dialogId);

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return [];
		}

		return $result->getData();
	}
}
