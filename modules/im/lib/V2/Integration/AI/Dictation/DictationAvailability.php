<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\AI\Dictation;

use Bitrix\Im\V2\Application\Features;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\ChatError;
use Bitrix\Im\V2\Chat\CopilotChat;
use Bitrix\Im\V2\Integration\AI\CopilotError;
use Bitrix\Im\V2\Integration\AI\Restriction;
use Bitrix\Im\V2\Result;

/**
 * Dictation belongs to the personal one-to-one chat with the copilot and to nothing else.
 */
class DictationAvailability
{
	// A one-to-one copilot chat holds exactly the user and the bot; CopilotChat extends
	// GroupChat, so the type alone does not exclude multi-user copilot chats.
	private const ONE_TO_ONE_USER_COUNT = 2;

	public function check(Chat $chat, int $userId): Result
	{
		$result = new Result();

		if (!Features::isCopilotDictationAvailable())
		{
			return $result->addError(new DictationError(DictationError::NOT_AVAILABLE));
		}

		if (!$chat instanceof CopilotChat || $chat->getUserCount() > self::ONE_TO_ONE_USER_COUNT)
		{
			return $result->addError(new CopilotError(CopilotError::WRONG_CHAT_TYPE));
		}

		if ($chat->getRelationByUserId($userId) === null)
		{
			return $result->addError(new ChatError(ChatError::ACCESS_DENIED));
		}

		// Recognition keeps a refusal code of its own; the portal flag above requires it today,
		// so this branch only guards the two gates against drifting apart.
		if (!(new Restriction())->isTranscriptionActive())
		{
			return $result->addError(new CopilotError(CopilotError::TRANSCRIPTION_NOT_ACTIVE));
		}

		return $result;
	}
}
