<?php

namespace Bitrix\Main\Localization\Internal;

use Bitrix\Main\ArgumentException;

/**
 * Converts the content of a language file of one format to messages and back.
 *
 * @internal
 */
interface LangFileCodec
{
	/**
	 * Returns messages of the content without executing it.
	 *
	 * @param string $content
	 * @return array|null Message texts by codes or null if the content is not a valid language file.
	 */
	public function decode(string $content): ?array;

	/**
	 * Returns the content of the language file with the messages.
	 *
	 * @param array $messages Message texts by codes.
	 * @return string
	 * @throws ArgumentException If a message is not a string.
	 */
	public function encode(array $messages): string;
}
