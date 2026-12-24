<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Enum;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

/**
 * The refusal codes of the launch contract. The client tells the cases apart by the code alone, so
 * the value of a case is the code of the contract and must stay as it is written there; the message
 * beside it is only shown to a person.
 *
 * Messages carry no numbers: the limits live in code, and a number repeated in a phrase would go on
 * living after the limit had changed.
 */
enum ErrorCode: string
{
	case PersonalLimitReached = 'PERSONAL_LIMIT_REACHED';
	case TitleRequired = 'TITLE_REQUIRED';
	case TitleTooLong = 'TITLE_TOO_LONG';
	case InstructionTooLong = 'INSTRUCTION_TOO_LONG';
	case ItemNotFound = 'ITEM_NOT_FOUND';
	case AccessDenied = 'ACCESS_DENIED';

	public function toError(): Error
	{
		return new Error($this->getMessage(), $this->value);
	}

	/**
	 * Falls back to the code itself: a refusal with no text is still a refusal, and swallowing it
	 * would leave the caller with an empty message.
	 */
	public function getMessage(): string
	{
		return (string)(Loc::getMessage($this->getPhraseCode()) ?? $this->value);
	}

	public function getPhraseCode(): string
	{
		return 'AIASSISTANT_REQUEST_TEMPLATE_ERROR_' . $this->value;
	}
}
