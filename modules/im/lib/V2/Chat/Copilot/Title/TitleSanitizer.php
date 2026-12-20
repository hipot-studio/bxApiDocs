<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Chat\Copilot\Title;

final class TitleSanitizer
{
	public static function sanitize(string $text, int $copilotBotId, int $limit = 255): string
	{
		if ($limit <= 0 || preg_match('//u', $text) !== 1)
		{
			return '';
		}

		$text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = preg_replace('~<\s*(script|style)\b[^>]*>.*?<\s*/\s*\1\s*>~isu', ' ', $text) ?? '';
		$text = preg_replace('~<\s*(script|style)\b[^>]*>.*$~isu', ' ', $text) ?? '';
		$text = preg_replace('~<((?:https?://|www\.)[^\s<>]+)>~iu', '$1', $text) ?? '';
		$text = preg_replace('~</?(?:p|div|br|li|h[1-6]|pre|blockquote|tr)\b[^>]*>~iu', ' ', $text) ?? '';
		$text = preg_replace('~<!--.*?-->|</?[a-z][a-z0-9:-]*(?:\s[^>]*)?/?>~isu', '', $text) ?? '';

		if ($copilotBotId > 0)
		{
			$text = preg_replace(
				'~\[USER=' . $copilotBotId . '(?:\s[^\]]*)?\].*?\[/USER\]~isu',
				' ',
				$text,
			) ?? '';
		}
		$text = preg_replace('~\[URL=[^\]]+\](.*?)\[/URL\]~isu', '$1', $text) ?? '';
		$text = preg_replace(
			'~!?\[([^\]\r\n]+)\](?<destination>\((?:[^()\r\n]|(?&destination))*\))~u', '$1', $text,
		) ?? '';
		$text = str_replace('#BR#', "\n", $text);
		$text = preg_replace(
			'~\[/?(?:b|i|u|s|code|quote|list|url|user|chat|context|dialog|size|color|send|put|call|pch|img)'
			. '(?:[=\s][^\]]*)?\]|\[\*\]~iu',
			' ',
			$text,
		) ?? '';
		$text = preg_replace('~\[(?:attach|disk|rating|icon|timestamp)=[^\]]*\]~iu', ' ', $text) ?? '';
		$text = preg_replace('~^\h*(?:`{3,}|\~{3,})[^\r\n]*$~mu', '', $text) ?? '';
		$text = preg_replace('~^\h*(?:#{1,6}\h+|(?:>\h*)+|[-+*]\h+|\d+[.)]\h+)~mu', '', $text) ?? '';
		$text = preg_replace('~`([^`]+)`~su', '$1', $text) ?? '';
		for ($pass = 0; $pass < 3; $pass++)
		{
			$text = preg_replace('~(?<![\p{L}\p{N}])([*_]{1,3})(.+?)\1(?![\p{L}\p{N}])~su', '$2', $text) ?? '';
		}
		$text = preg_replace_callback(
			'~(?:https?://|www\.)[^\s<>\[\]]+~iu',
			static function (array $match): string {
				$url = rtrim($match[0], '.,;:!?)]}');
				$suffix = substr($match[0], strlen($url));
				$host = parse_url(str_starts_with(strtolower($url), 'www.') ? 'https://' . $url : $url, PHP_URL_HOST);
				if (!is_string($host))
				{
					return '';
				}

				return preg_replace('/^www\./i', '', $host) . $suffix;
			},
			$text,
		) ?? '';
		$text = preg_replace_callback('/\X/u', static function (array $match): string {
			$emoji = '/[\p{Extended_Pictographic}\x{1F1E6}-\x{1F1FF}\x{1F3FB}-\x{1F3FF}]'
				. '|[#*0-9]\x{FE0F}?\x{20E3}/u';

			return preg_match($emoji, $match[0]) === 1 ? '' : $match[0];
		}, $text) ?? '';
		$text = preg_replace(
			'/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x9F\x{200B}\x{200E}\x{200F}'
			. '\x{202A}-\x{202E}\x{2060}-\x{206F}\x{FEFF}\x{FE0E}\x{FE0F}\x{20E3}\x{E0020}-\x{E007F}]/u',
			'',
			$text,
		) ?? '';
		// Join controls inside words are significant in Persian and several Indic scripts.
		$text = preg_replace(
			'/(?<![\p{L}\p{M}])[\x{200C}\x{200D}]|[\x{200C}\x{200D}](?![\p{L}\p{M}])/u',
			'',
			$text,
		) ?? '';
		$text = trim(preg_replace('/[\s\p{Z}]+/u', ' ', $text) ?? '');
		preg_match_all('/\X/u', $text, $graphemes);
		if (count($graphemes[0]) <= $limit && mb_strlen($text) <= 255)
		{
			return $text;
		}

		$result = '';
		foreach (array_slice($graphemes[0], 0, $limit - 1) as $grapheme)
		{
			if (mb_strlen($result . $grapheme) > 254)
			{
				break;
			}
			$result .= $grapheme;
		}

		return rtrim($result) . '…';
	}
}
