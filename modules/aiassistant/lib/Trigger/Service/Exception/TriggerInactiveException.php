<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Service\Exception;

class TriggerInactiveException extends \DomainException
{
    public function getErrorCode(): string { return 'trigger_inactive'; }
}
