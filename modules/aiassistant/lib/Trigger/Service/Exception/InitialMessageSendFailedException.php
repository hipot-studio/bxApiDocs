<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Service\Exception;

final class InitialMessageSendFailedException extends \RuntimeException
{
	public function __construct(
		string $message,
		private readonly ?int $chatId = null,
		?\Throwable $previous = null,
	)
	{
		parent::__construct($message, 0, $previous);
	}

	public function getErrorCode(): string
	{
		return 'initial_message_send_failed';
	}

	public function getChatId(): ?int
	{
		return $this->chatId;
	}
}
