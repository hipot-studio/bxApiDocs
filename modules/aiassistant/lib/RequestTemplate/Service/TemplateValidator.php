<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Service;

use Bitrix\AiAssistant\RequestTemplate\Enum\ErrorCode;
use Bitrix\Im\V2\Message;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

/**
 * The fields of a personal record held against their limits, in one place before the writing: a
 * check repeated at every caller is a check that one caller is going to be missing.
 *
 * Both limits come from where they are already stated - the width of the column for the title and
 * the constant of im for the instruction - and neither is written out a second time here.
 */
final class TemplateValidator
{
	/** The width of TITLE in the schema and the length the contract states. */
	public const TITLE_MAX_LENGTH = 70;

	/** The limit of im for the portals that do not carry the module. */
	private const INSTRUCTION_MAX_LENGTH_WITHOUT_IM = 20000;

	public function validate(string $title, string $instruction): Result
	{
		$result = new Result();

		if (trim($title) === '')
		{
			$result->addError(ErrorCode::TitleRequired->toError());
		}
		elseif (mb_strlen($title) > self::TITLE_MAX_LENGTH)
		{
			$result->addError(ErrorCode::TitleTooLong->toError());
		}

		if (mb_strlen($instruction) > $this->getInstructionMaxLength())
		{
			$result->addError(ErrorCode::InstructionTooLong->toError());
		}

		return $result;
	}

	/**
	 * The instruction leaves as a message of the messenger, so its limit is the limit of a message
	 * and is read from im rather than copied: a copy would outlive the change of the original.
	 */
	public function getInstructionMaxLength(): int
	{
		if (!Loader::includeModule('im'))
		{
			return self::INSTRUCTION_MAX_LENGTH_WITHOUT_IM;
		}

		return Message::MESSAGE_MAX_LENGTH;
	}
}
