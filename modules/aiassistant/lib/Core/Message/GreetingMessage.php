<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Message;

use Bitrix\AiAssistant\Core\Enum\MessageType;

class GreetingMessage extends Message
{
	protected MessageType $type = MessageType::Greeting;
}