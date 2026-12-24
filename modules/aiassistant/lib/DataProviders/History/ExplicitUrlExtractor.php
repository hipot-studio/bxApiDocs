<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\DataProviders\History;

use Bitrix\AiAssistant\DataProviders\History\BbCode\TagRegistry;

/** Explicit message text only; never pass attachments, source fields or assembled context here. */
final class ExplicitUrlExtractor
{
	public static function extract(string $text): array
	{
		$urls = [];
		$text = self::removeServiceTags($text);
		foreach (TagRegistry::PRESERVED as $tag)
		{
			if ($tag['probe'] !== '[url')
			{
				continue;
			}
			$text = preg_replace_callback($tag['pattern'], static function (array $match) use (&$urls): string {
				$target = trim(substr($match[1], strpos($match[1], '=') + 1, -1));
				if (preg_match('~^https?://[^\s<>"]+$~iu', $target))
				{
					$urls[] = $target;
				}
				// A label resembling another URL does not grant access to that other address.
				return ' ';
			}, $text) ?? '';
		}

		// Other tag attributes (including defused malformed tags) are not published hyperlinks.
		$text = preg_replace('/\[Quote(?: by [^\]]*)?\]/i', ' ', $text) ?? '';
		$text = preg_replace([
			'/\[(b|u|i|s|code|quote|url)\](?!=)([^\[]+)\[\/\1\]/iu',
			'/\[(size)=\d+\]([^\[]+)\[\/\1\]/iu',
			'/\[(color)=#[0-9a-f]{3}(?:[0-9a-f]{3})?\]([^\[]+)\[\/\1\]/iu',
		], ' $2 ', $text) ?? '';
		$text = preg_replace('/\[(?:\/(?:b|u|i|s|code|size|color|url|quote)\b|(?:source|img|USER|CHAT|dialog|context|PCH|CALL|SEND|PUT|ATTACH)\b|[a-z]+\s*=)[^\]]*\]|［[^］]*］/iu', ' ', $text) ?? '';
		preg_match_all('~https?://[^\s<>{}"［］]+~iu', $text, $matches);
		foreach ($matches[0] as $url)
		{
			$url = preg_replace('/[.,;:!…`»”“’\x27]+$/u', '', $url) ?? '';
			foreach (['(' => ')', '[' => ']'] as $open => $close)
			{
				$excess = substr_count($url, $close) - substr_count($url, $open);
				if ($excess > 0)
				{
					$trailing = strlen($url) - strlen(rtrim($url, $close));
					if ($trailing < $excess)
					{
						continue 2;
					}
					$url = substr($url, 0, -$excess);
				}
				elseif ($excess < 0)
				{
					// Refuse the whole unsupported token, never authorize a different path prefix.
					continue 2;
				}
			}
			$url = preg_replace('/[.,;:!…`»”“’\x27]+$/u', '', $url) ?? '';
			if ($url !== '')
			{
				$urls[] = $url;
			}
		}

		return array_values(array_unique($urls));
	}

	private static function removeServiceTags(string $text): string
	{
		preg_match_all('/\[(?=(source|img|USER|CHAT|dialog|context|PCH|CALL|SEND|PUT)\b)/i', $text, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
		$cursor = 0;
		$openingEnd = -1;
		$missingClosers = [];
		$result = '';
		foreach ($tags as $tag)
		{
			$start = $tag[0][1];
			$name = strtolower($tag[1][0]);
			if ($start < $cursor || isset($missingClosers[$name]))
			{
				continue;
			}
			if ($openingEnd < $start)
			{
				$openingEnd = strpos($text, ']', $start);
				if ($openingEnd === false)
				{
					break;
				}
			}
			$closingTag = '[/' . $name . ']';
			$closingStart = stripos($text, $closingTag, $openingEnd + 1);
			if ($closingStart === false)
			{
				// Search an unmatched suffix at most once per service-tag name.
				$missingClosers[$name] = true;
				continue;
			}
			$result .= substr($text, $cursor, $start - $cursor);
			$cursor = $closingStart + strlen($closingTag);
		}

		return $result . substr($text, $cursor);
	}
}
