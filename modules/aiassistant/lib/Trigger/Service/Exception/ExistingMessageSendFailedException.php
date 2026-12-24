<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Service\Exception;

final class ExistingMessageSendFailedException extends \RuntimeException
{
	public function __construct(string $message, ?\Throwable $previous = null)
	{
		parent::__construct($message, 0, $previous);
	}

	public function getErrorCode(): string
	{
		return 'existing_message_send_failed';
	}
}
