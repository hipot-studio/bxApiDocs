<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Service\Exception;

class AccessDeniedException extends \DomainException
{
    public function getErrorCode(): string { return 'forbidden_for_user'; }
}
