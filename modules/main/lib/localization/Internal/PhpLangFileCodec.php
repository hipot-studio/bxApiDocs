<?php

namespace Bitrix\Main\Localization\Internal;

use Bitrix\Main\ArgumentException;

/**
 * PHP language file of $MESS["CODE"] = "text"; statements. The file is parsed by tokens, never executed.
 *
 * @internal
 */
final class PhpLangFileCodec implements LangFileCodec
{
	private const OPEN_TAG = '<?php';
	private const DOUBLE_QUOTED_ESCAPES = ['\\' => '\\\\', '"' => '\\"', '$' => '\\$'];

	public function decode(string $content): ?array
	{
		return PhpLangFileParser::parse($content);
	}

	public function encode(array $messages): string
	{
		$content = self::OPEN_TAG . "\n";
		foreach ($messages as $code => $text)
		{
			if (!is_string($text))
			{
				throw new ArgumentException("Message \"{$code}\" must be a string.", 'messages');
			}

			$content .= '$MESS[' . self::quote((string)$code) . '] = ' . self::quote($text) . ";\n";
		}

		return $content;
	}

	private static function quote(string $text): string
	{
		return '"' . strtr($text, self::DOUBLE_QUOTED_ESCAPES) . '"';
	}
}
