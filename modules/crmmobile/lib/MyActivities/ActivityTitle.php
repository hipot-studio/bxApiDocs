<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\MyActivities;

/**
 * Title of an activity in the list: the subject, otherwise the first non-empty line of the description.
 * An empty title is shown by the client as "No subject".
 * The preview of the description is the rest: the description lines without the one taken for the title.
 */
final class ActivityTitle
{
	public const MAX_LENGTH = 200;
	public const PREVIEW_MAX_LENGTH = 300;

	// Length of the description start that is parsed: a few lines of text, or a mail head with styles.
	// The database cuts the start in characters, the parser cuts it in bytes.
	public const TEXT_PARSE_LIMIT = 2048;
	public const HTML_PARSE_LIMIT = 8192;

	public static function fromRow(array $row): string
	{
		$title = trim((string)($row['SUBJECT'] ?? ''));
		if ($title === '')
		{
			$title = self::descriptionLines($row, 1)[0] ?? '';
		}

		return mb_substr($title, 0, self::MAX_LENGTH);
	}

	/**
	 * The title and the preview from one parse of the description; the title is the same as of fromRow().
	 *
	 * @return array{title: string, descriptionPreview: string}
	 */
	public static function withPreview(array $row): array
	{
		$lines = self::descriptionLines($row);
		$title = trim((string)($row['SUBJECT'] ?? ''));
		if ($title === '')
		{
			$title = array_shift($lines) ?? '';
		}

		return [
			'title' => mb_substr($title, 0, self::MAX_LENGTH),
			'descriptionPreview' => mb_substr(implode(' ', $lines), 0, self::PREVIEW_MAX_LENGTH),
		];
	}

	/**
	 * Non-empty trimmed lines of the plain description start.
	 *
	 * @return string[]
	 */
	private static function descriptionLines(array $row, ?int $limit = null): array
	{
		$description = (string)($row['DESCRIPTION'] ?? '');
		if (trim($description) === '')
		{
			return [];
		}

		$type = (int)($row['DESCRIPTION_TYPE'] ?? \CCrmContentType::PlainText);
		$isCut = (bool)($row['DESCRIPTION_IS_CUT'] ?? false);
		$text = DescriptionText::toPlain(self::cutForParsing($description, $type, $isCut), $type);

		$lines = [];
		$offset = 0;
		while (preg_match('/\V+/u', $text, $matches, PREG_OFFSET_CAPTURE, $offset))
		{
			// Not trim(): its character list is bytewise and would cut a byte of a multibyte character next to NBSP
			$line = preg_replace('/^[\s\x{00A0}\x{0}]+|[\s\x{00A0}\x{0}]+$/u', '', $matches[0][0]) ?? '';
			if ($line !== '')
			{
				$lines[] = $line;
				if ($limit !== null && count($lines) >= $limit)
				{
					break;
				}
			}
			$offset = $matches[0][1] + strlen($matches[0][0]);
		}

		return $lines;
	}

	public static function parseLimit(int $type): int
	{
		return $type === \CCrmContentType::Html ? self::HTML_PARSE_LIMIT : self::TEXT_PARSE_LIMIT;
	}

	/**
	 * The markup is parsed with regular expressions whose cost grows faster than the text,
	 * and a description has no length limit: only its start is parsed.
	 * A description already cut by the reader may be shorter than the limit, so its end is cleaned by the flag.
	 */
	private static function cutForParsing(string $description, int $type, bool $isCut): string
	{
		$isHtml = $type === \CCrmContentType::Html;
		$limit = self::parseLimit($type);
		if (!$isCut && strlen($description) <= $limit)
		{
			return $description;
		}

		$cut = mb_strcut($description, 0, $limit, 'UTF-8');
		if ($isHtml)
		{
			$cut = self::cutUnclosed($cut, ['<script', '<style', '<svg', '<select'], '</', '>');

			return preg_replace('/<[^>]*$/u', '', $cut) ?? $cut;
		}
		if ($type === \CCrmContentType::BBCode)
		{
			$cut = self::cutUnclosed($cut, ['[img', '[video'], '[/', ']');

			return preg_replace('/\[[^\]]*$/u', '', $cut) ?? $cut;
		}

		return $cut;
	}

	/**
	 * Drops a content tag that the cut left without its closing tag, so its content does not become text.
	 *
	 * @param string[] $openings
	 */
	private static function cutUnclosed(string $text, array $openings, string $closePrefix, string $closeSuffix): string
	{
		foreach ($openings as $opening)
		{
			$position = strripos($text, $opening);
			$closing = $closePrefix . substr($opening, 1) . $closeSuffix;
			if ($position !== false && stripos($text, $closing, $position) === false)
			{
				$text = substr($text, 0, $position);
			}
		}

		return $text;
	}
}
