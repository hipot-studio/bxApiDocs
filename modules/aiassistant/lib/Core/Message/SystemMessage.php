<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Message;

use Bitrix\AiAssistant\Core\Enum\MessageType;
use Bitrix\AiAssistant\Core\Message\Parameter\DefaultParameter;

class SystemMessage extends DefaultMessage
{
	protected MessageType $type = MessageType::System;

	public function __construct(string $content)
	{
		parent::__construct($content);
		$this->addParam(new DefaultParameter('isSystem', true));
	}
}