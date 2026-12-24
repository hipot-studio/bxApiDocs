<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Enum;

enum MessageType: string
{
	case Default = 'Default';
	case System = 'System';
	case Greeting = 'Greeting';
	case ButtonClicked = 'ButtonClicked';
	case AskMessage = 'AskMessage';
	case ErrorMessage = 'ErrorMessage';
	case StatusMessage = 'StatusMessage';
	case PendingResponse = 'PendingResponse';

	public function shouldSkipContext(): bool
	{
		return in_array($this, [
			self::ErrorMessage,
			self::StatusMessage,
			self::AskMessage,
			self::ButtonClicked,
			self::PendingResponse,
		]);
	}

	/**
	 * A message of this type is not an answer of the assistant, so the search for the answer to
	 * repeat looks straight through it and a publication path does not mark it as repeatable.
	 * Not shouldSkipContext(): the two sets disagree on the pending bubble, the greeting and the
	 * service record.
	 */
	public function isTransparentForRegeneration(): bool
	{
		return in_array($this, [
			self::System,
			self::StatusMessage,
			self::ErrorMessage,
			self::Greeting,
			self::AskMessage,
			self::ButtonClicked,
		], true);
	}
}
