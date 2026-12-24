<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Message;

use Bitrix\AiAssistant\Core\Enum\MessageType;
use Bitrix\AiAssistant\Core\Message\Parameter\DefaultParameter;

class AskMessage extends Message
{
	protected MessageType $type = MessageType::AskMessage;

	public function __construct(string $content, int $ttl = 3600)
	{
		parent::__construct($content);
		$this->addParam(new DefaultParameter('ttl', $ttl));
	}
}