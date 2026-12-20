<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Chat\Copilot;

use Bitrix\AiAssistant\RemoteMcp\Contract\McpSelectionContract;
use Bitrix\AiAssistant\RemoteMcp\Dto\CopilotMcpAuth;
use Bitrix\AiAssistant\RemoteMcp\Service\McpSelectionService;
use Bitrix\Im\V2\Application\Features;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;

/**
 * Injects the per-user `mcpAuths` selection into an already-assembled `copilot.chats[]` REST block.
 *
 * The selection is a PER-USER choice (it is stored by userId + chatId), so it is attached ONLY on
 * the synchronous per-user chat load path, where $userId is the authenticated request user. It is
 * deliberately kept OUT of the shared popup-DTO layer (CopilotPopupItem::getChatsForRest), because
 * that layer is reused by broadcast payloads (recent list, chats sync, recent-preview pull): there
 * one payload is built for many recipients, and a selection resolved from the ambient context user
 * would leak to all of them. That layer also serves chat lists, where a per-chat lookup would be an
 * N+1; the chat load resolves a single chat.
 */
class McpSelectionEnricher
{
	/**
	 * Adds the selection to every element of $rest['copilot']['chats'] on behalf of $userId:
	 * `mcpAuths` holds the whole stored set, an empty list meaning nothing is selected. Both keys
	 * stay absent while the feature is off, which is how the client tells "no selection" from
	 * "nothing is known".
	 *
	 * `mcpAuth` repeats the first element of the set and is kept for the transition period only:
	 * im.v2.Chat.load is a public response, and consumers outside this repository are unknown. It
	 * is dropped by a follow-up task once the multiple selection is fully rolled out.
	 */
	public function enrich(array $rest, int $userId): array
	{
		$chats = $rest['copilot']['chats'] ?? null;
		if (empty($chats) || !is_array($chats))
		{
			return $rest;
		}

		// The feature check does not imply the aiassistant module: an absent module reads as
		// "not restricted", so the module is loaded later, in isSelectionReadable().
		if (!Features::isAiAssistantMcpSelectionRestoreAvailable())
		{
			return $rest;
		}

		foreach ($rest['copilot']['chats'] as &$chat)
		{
			$auths = $this->getSelection($userId, $this->resolveGroupChatId($chat['dialogId'] ?? null));
			$chat['mcpAuths'] = $auths;
			$chat['mcpAuth'] = $auths[0] ?? null;
		}
		unset($chat);

		return $rest;
	}

	/**
	 * Only the group-chat form is parsed, and it is parsed by pattern, as in DialogChatIdResolver:
	 * Dialog::getChatId() falls through to CIMMessage::GetChatId() for a numeric dialogId, which
	 * creates a private chat as a side effect, and a read path must not create anything. Every
	 * other form reads as "no chat id" and is reported the same way as a chat without a dialogId.
	 */
	private function resolveGroupChatId(mixed $dialogId): int
	{
		if (!is_string($dialogId) || !preg_match('/^chat\d+$/i', $dialogId))
		{
			return 0;
		}

		return (int)mb_substr($dialogId, 4);
	}

	/**
	 * Every failure to read — an unresolved user, an unreachable entry point, a failed service call —
	 * is reported as an empty set: the client waits for this field before it sends, so leaving it out
	 * would cost the user the full send timeout on every message.
	 *
	 * @return list<array{id: int, name: string, icon: ?string, available: bool}>
	 */
	private function getSelection(int $userId, int $chatId): array
	{
		if ($userId <= 0 || $chatId <= 0 || !$this->isSelectionReadable())
		{
			return [];
		}

		$result = ServiceLocator::getInstance()
			->get(McpSelectionService::class)
			->getWithoutRefresh($userId, $chatId)
		;

		if (!$result->isSuccess())
		{
			return [];
		}

		$data = $result->getData();
		// The reading entry point reports one status for the whole set, so it describes every
		// connection of it until a per-connection answer appears.
		$available = ($data['status'] ?? '') === McpSelectionContract::STATUS_SELECTED;

		$auths = [];
		foreach ($data['auths'] ?? [] as $auth)
		{
			if (!$auth instanceof CopilotMcpAuth)
			{
				continue;
			}

			$auths[] = [
				'id' => $auth->id,
				'name' => $auth->name,
				'icon' => $auth->icon,
				'available' => $available,
			];
		}

		return $auths;
	}

	/**
	 * The read-only entry point ships with the aiassistant module on its own schedule: until it
	 * lands, report "no selection" instead of fataling when the feature flag is enabled early.
	 */
	protected function isSelectionReadable(): bool
	{
		return Loader::includeModule('aiassistant')
			&& method_exists(McpSelectionService::class, 'getWithoutRefresh');
	}
}
