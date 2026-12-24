<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Service\Exception;

class TriggerNotFoundException extends \DomainException
{
    public function getErrorCode(): string { return 'trigger_not_found'; }
}
