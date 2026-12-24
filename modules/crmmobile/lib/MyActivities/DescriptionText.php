<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\MyActivities;

/**
 * Description of an activity as plain text: the client shows it as native text, so no markup reaches it.
 */
final class DescriptionText
{
	private const HTML_DELETE = [
		'#<img\s[^>]*>#is',
		'#</?a(\s[^>]*)?>#is',
	];

	// Tags whose content is dropped together with them
	private const BB_CODE_CONTENT_DELETE = ['img', 'video'];
	// A tag value never spans "[": an unclosed tag then fails at the next tag instead of at the end of the text
	private const BB_CODE_URL = '#\[url\s*=\s*[^\[\]]*\](.*?)\[/url\]#isu';
	private const BB_CODE_TAGS = '#\[/?(p|b|i|u|s|list|code|quote|size|font|color|url|img|video|td|tr|table|file'
		. '|document id|disk file id|user|project|left|right|center|justify|cut|\*)(=[^\[\]]*|\s[^\[\]]*)?\]#isu'
	;

	public static function toPlain(string $text, int $type): string
	{
		return match ($type)
		{
			\CCrmContentType::Html => self::fromHtml($text),
			\CCrmContentType::BBCode => self::fromBbCode($text),
			default => $text,
		};
	}

	private static function fromHtml(string $html): string
	{
		$text = HTMLToTxt($html, '', self::HTML_DELETE, 0);
		$text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

		return self::normalizeLineBreaks($text);
	}

	private static function fromBbCode(string $bbCode): string
	{
		$text = $bbCode;
		foreach (self::BB_CODE_CONTENT_DELETE as $tag)
		{
			$pattern = '#\[' . $tag . '[^\[\]]*\].*?\[/' . $tag . '\]#isu';
			$text = self::replaceUpToLastClosing($text, '[/' . $tag . ']', $pattern, '');
		}
		$text = self::replaceUpToLastClosing($text, '[/url]', self::BB_CODE_URL, '$1');
		$text = preg_replace(self::BB_CODE_TAGS, '', $text) ?? $text;

		return trim(self::normalizeLineBreaks($text));
	}

	/**
	 * A lazy match of a paired tag scans from every unclosed opening tag to the end of the text, which is
	 * quadratic. The pattern is applied only up to the last closing tag: every opening tag there has a closing one.
	 */
	private static function replaceUpToLastClosing(
		string $text,
		string $closing,
		string $pattern,
		string $replacement,
	): string
	{
		$end = strripos($text, $closing);
		if ($end === false)
		{
			return $text;
		}

		$end += strlen($closing);
		$head = substr($text, 0, $end);

		return (preg_replace($pattern, $replacement, $head) ?? $head) . substr($text, $end);
	}

	private static function normalizeLineBreaks(string $text): string
	{
		return str_replace(["\r\n", "\r"], "\n", $text);
	}
}
