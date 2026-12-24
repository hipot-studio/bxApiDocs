<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Service\Exception;

class ChatResolutionLockException extends \RuntimeException
{
	public function getErrorCode(): string { return 'chat_resolution_lock_timeout'; }
}
