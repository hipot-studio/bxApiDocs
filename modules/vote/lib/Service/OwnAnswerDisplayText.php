<?php

namespace Bitrix\Vote\Service;

use Bitrix\Main\Localization\Loc;

/**
 * The text of the own answer as it is shown: a vote without the text gets a stub phrase.
 *
 * @internal
 */
final class OwnAnswerDisplayText
{
	public static function get(string $text): string
	{
		if ($text === '')
		{
			return (string)Loc::getMessage('VOTE_OWN_ANSWER_DISPLAY_TEXT_EMPTY');
		}

		return $text;
	}
}
