<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Service\Exception;

class InvalidRequestException extends \DomainException
{
    public function __construct(private readonly string $errorCode, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $errorCode);
    }

    public function getErrorCode(): string { return $this->errorCode; }
}
