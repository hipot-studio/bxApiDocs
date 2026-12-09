<?php

namespace Bitrix\Main\Localization\Internal;

use Bitrix\Main\ArgumentException;

/**
 * JS language file of the format: BX.Loc.setMessage({"CODE": "text", ...});
 * The browser loads the file as a script, the server parses it as JSON.
 *
 * @internal
 */
final class JsLangFileCodec implements LangFileCodec
{
	private const CALL = 'BX.Loc.setMessage(';
	private const BOM = "\xEF\xBB\xBF";
	private const JSON_FLAGS = JSON_HEX_TAG
		| JSON_HEX_AMP
		| JSON_UNESCAPED_UNICODE
		| JSON_UNESCAPED_SLASHES
		| JSON_THROW_ON_ERROR
	;

	public function decode(string $content): ?array
	{
		if (!preg_match('/^\s*BX\.Loc\.setMessage\((.*)\);?\s*$/s', self::removeBom($content), $matches))
		{
			return null;
		}

		// an array, not an object, accepts any code, e.g. starting with a zero byte
		$messages = json_decode($matches[1], true);
		if (!is_array($messages) || !str_starts_with(ltrim($matches[1]), '{'))
		{
			return null;
		}

		return array_filter($messages, 'is_string');
	}

	/**
	 * Returns the content with one message per line. The content is safe to be served as a script.
	 *
	 * @param array $messages Message texts by codes.
	 * @return string
	 * @throws ArgumentException If a message is not a string or is not valid UTF-8.
	 */
	public function encode(array $messages): string
	{
		if (empty($messages))
		{
			return self::CALL . "{});\n";
		}

		$lines = [];
		foreach ($messages as $code => $text)
		{
			if (!is_string($text))
			{
				throw new ArgumentException("Message \"{$code}\" must be a string.", 'messages');
			}

			try
			{
				$lines[] = "\t"
					. json_encode((string)$code, self::JSON_FLAGS)
					. ': '
					. json_encode($text, self::JSON_FLAGS);
			}
			catch (\JsonException $exception)
			{
				throw new ArgumentException('Messages must be valid UTF-8.', 'messages', $exception);
			}
		}

		return self::CALL . "{\n" . implode(",\n", $lines) . "\n});\n";
	}

	private static function removeBom(string $content): string
	{
		return str_starts_with($content, self::BOM) ? substr($content, strlen(self::BOM)) : $content;
	}
}
