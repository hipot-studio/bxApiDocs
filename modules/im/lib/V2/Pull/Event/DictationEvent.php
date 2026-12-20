<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Pull\Event;

use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Integration\AI\Dictation\DictationStatus;
use Bitrix\Im\V2\Pull\EventType;

/**
 * The recognized dictation reaches the author of the record and nobody else: the text has not
 * become a message, and the other members of the chat are waiting for nothing.
 */
class DictationEvent extends BaseChatEvent
{
	public function __construct(
		Chat $chat,
		private readonly int $userId,
		private readonly string $dictationId,
		private readonly DictationStatus $status,
		private readonly ?string $text,
		private readonly ?string $errorCode,
		private readonly ?array $customData = null,
	)
	{
		parent::__construct($chat);
	}

	protected function getBasePullParamsInternal(): array
	{
		return [
			'dictationId' => $this->dictationId,
			'status' => $this->status->value,
			'text' => $this->text,
			'errorCode' => $this->errorCode,
			'customData' => $this->customData,
		];
	}

	protected function getType(): EventType
	{
		return EventType::Dictation;
	}

	protected function getRecipients(): array
	{
		return [$this->userId];
	}

	public function shouldSendToOnlySpecificRecipients(): bool
	{
		return true;
	}
}
