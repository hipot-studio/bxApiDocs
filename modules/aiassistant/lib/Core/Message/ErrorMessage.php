<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Message;

use Bitrix\AiAssistant\Core\Enum\MessageType;
use Bitrix\AiAssistant\Core\Message\Parameter\DefaultParameter;
use Bitrix\Im\V2\Message\Params;
use Bitrix\Main\Localization\Loc;

class ErrorMessage extends SystemMessage
{
	protected MessageType $type = MessageType::ErrorMessage;

	public function __construct(string $content, $errorCode, $replayMessageId = null, $showRepeatButton = false, string $langId = 'en')
	{
		parent::__construct($content);
		$this->addParam(new DefaultParameter('errorCode', $errorCode));
		if (is_numeric($replayMessageId) && (int)$replayMessageId > 0)
		{
			$this->addParam(new DefaultParameter(Params::COPILOT_TRIGGER_MESSAGE_ID, (int)$replayMessageId));
		}
		if ($showRepeatButton)
		{
			$this->addButton(
				Loc::getMessage('AIASSISTANT_REPEAT_REQUEST', null, $langId),
				'',
				null,
				'repeatRequest',
				['repeatMessageId' => $replayMessageId]
			);
		}
	}

}