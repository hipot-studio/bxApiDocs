<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Internal\Service\ReportText;

/**
 * Splits a work report text into the lines a plain text field shows. A line break, a list item and the bounds
 * of a list or a paragraph end a line, two adjacent paragraphs are parted by one blank line. The inline markup
 * of a line stays in its slice of the source text, lists, paragraphs and tags spanning lines are its containers.
 */
final class ReportTextLineProjector
{
	private const PARAGRAPH_OPEN = 'paragraphOpen';
	private const PARAGRAPH_CLOSE = 'paragraphClose';
	private const LINE_BREAK = 'lineBreak';
	private const ITEM_MARKER = 'itemMarker';
	private const LIST_OPEN = 'listOpen';
	private const LIST_CLOSE = 'listClose';
	private const TAG = 'tag';
	private const TEXT = 'text';

	private const TOKEN_TYPES = [
		self::PARAGRAPH_OPEN,
		self::PARAGRAPH_CLOSE,
		self::LINE_BREAK,
		self::ITEM_MARKER,
		self::LIST_OPEN,
		self::LIST_CLOSE,
		self::TAG,
		self::TEXT,
	];

	// The editor puts the content of a paragraph on its own lines: those line breaks belong to the paragraph tags
	private const TOKEN_PATTERN
		= '~\G(?:(?<paragraphOpen>\[p\](?:\r?\n)?)'
		. '|(?<paragraphClose>(?:\r?\n)?\[/p\])'
		. '|(?<lineBreak><br\b[^>]*+>|\r?\n)'
		. '|(?<itemMarker>\[\*\])'
		. '|(?<listOpen>\[list\b[^\]\n]*+\])'
		. '|(?<listClose>\[/list\])'
		. '|(?<tag><[^>\n]++>|\[/?[a-z][^\]\n]*+\])'
		. '|(?<text>[^<\[\r\n]++|[<\[\r]))~i'
	;

	private const ATOMIC_TAG_KEYS = ['[table', '[code'];
	private const MAX_BYTES = 262144;
	private const MAX_TOKENS = 8192;
	private const MAX_DEPTH = 64;
	private const MAX_CONTAINER_REFERENCES = 8192;

	/**
	 * Returns the lines of the text: visible ones, blank ones and the ones of markup only.
	 *
	 * @return list<ReportTextLine>|null null when projection exceeds its budget
	 */
	public function project(string $text, int $maxLines): ?array
	{
		$tokens = $this->tokenize($text);
		if ($tokens === null)
		{
			return null;
		}

		$lines = $this->splitIntoLines($tokens, $maxLines);

		return $lines === null ? null : $this->buildLines($tokens, $lines);
	}

	/**
	 * Returns the text as a plain text field shows it: the visible and the blank lines joined by a line break.
	 *
	 * @param string $text
	 * @return string
	 */
	public function toPlain(string $text): string
	{
		$tokens = $this->tokenize($text);
		if ($tokens === null)
		{
			return $this->toPlainWithoutProjection($text);
		}

		$plainLines = [];
		foreach ($this->splitIntoLines($tokens, null) ?? [] as $line)
		{
			if ($line['kind'] !== ReportTextLineKind::Invisible)
			{
				$plainLines[] = $line['plain'];
			}
		}

		return implode("\n", $plainLines);
	}

	private function toPlainWithoutProjection(string $text): string
	{
		if (!mb_check_encoding($text, 'UTF-8'))
		{
			return '';
		}

		$text = str_replace(["\r\n", '[*]'], ["\n", "\n"], $text);
		$text = (string)preg_replace('~<br\b[^<>]*+>|\[/?(?:p|list)(?:=[^\[\]\r\n]*+)?\]~i', "\n", $text);
		$text = (string)preg_replace('~\[/?[a-z][^\[\]\r\n]*+\]~i', ' ', $text);
		$text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = (string)preg_replace('/[^\S\n]++/', ' ', $text);

		return trim((string)preg_replace('/ *\n[ \n]*+/', "\n", $text));
	}

	/**
	 * @return list<array{type: string, value: string, offset: int}>|null
	 */
	private function tokenize(string $text): ?array
	{
		$length = strlen($text);
		if ($length > self::MAX_BYTES || !mb_check_encoding($text, 'UTF-8'))
		{
			return null;
		}

		$tokens = [];
		$offset = 0;
		$nextSquareClose = -1;
		$nextAngleClose = -1;
		$nextLineBreak = -1;
		while ($offset < $length)
		{
			if (count($tokens) >= self::MAX_TOKENS)
			{
				return null;
			}

			$char = $text[$offset];
			if ($char === '[' || $char === '<')
			{
				$lineBreak = $this->nextDelimiterOffset($text, "\n", $offset, $nextLineBreak);
				$canBeTag = $char === '['
					? $this->nextDelimiterOffset($text, ']', $offset, $nextSquareClose) < $lineBreak
					: $this->canStartHtmlTag($text, $offset, $lineBreak, $nextAngleClose);
				if (!$canBeTag)
				{
					$tokens[] = ['type' => self::TEXT, 'value' => $char, 'offset' => $offset++];

					continue;
				}
			}

			if (preg_match(self::TOKEN_PATTERN, $text, $match, PREG_OFFSET_CAPTURE, $offset) !== 1)
			{
				return null;
			}

			$offset = $match[0][1] + strlen($match[0][0]);
			foreach (self::TOKEN_TYPES as $type)
			{
				if (($match[$type][0] ?? '') !== '')
				{
					$tokens[] = ['type' => $type, 'value' => $match[$type][0], 'offset' => $match[$type][1]];

					break;
				}
			}
		}

		return $tokens;
	}

	private function canStartHtmlTag(string $text, int $offset, int $lineBreak, int &$nextAngleClose): bool
	{
		$close = $this->nextDelimiterOffset($text, '>', $offset, $nextAngleClose);

		return $close < $lineBreak
			|| ($close !== PHP_INT_MAX && preg_match('~\G<br\b~i', $text, offset: $offset) === 1);
	}

	private function nextDelimiterOffset(string $text, string $delimiter, int $offset, int &$nextOffset): int
	{
		// A failed search must not rescan the rest of the text for each opening delimiter.
		if ($nextOffset < $offset)
		{
			$position = strpos($text, $delimiter, $offset);
			$nextOffset = $position === false ? PHP_INT_MAX : $position;
		}

		return $nextOffset;
	}

	/**
	 * @param list<array{type: string, value: string, offset: int}> $tokens
	 */
	private function splitIntoLines(array $tokens, ?int $maxLines): ?array
	{
		$lines = [];
		$lineTokens = [];
		$structure = [];
		$lastVisibleKind = null;
		$isAfterLineBreak = false;
		$isItemHeadPending = false;
		$paragraphCloseEnd = null;
		$boundaryEnd = 0;

		foreach ($tokens as $index => $token)
		{
			$type = $token['type'];
			if ($type === self::TEXT || $type === self::TAG)
			{
				$lineTokens[] = $index;

				continue;
			}

			$line = $this->makeContentLine($tokens, $lineTokens, $structure, $isItemHeadPending);
			$lineTokens = [];
			if ($line !== null)
			{
				$lines[] = $line;
				if ($line['kind'] === ReportTextLineKind::Text)
				{
					$lastVisibleKind = ReportTextLineKind::Text;
				}
				$isAfterLineBreak = false;
				$isItemHeadPending = false;
				$paragraphCloseEnd = null;
			}

			if ($type === self::LINE_BREAK)
			{
				if ($isAfterLineBreak && $lastVisibleKind === ReportTextLineKind::Text)
				{
					$lines[] = $this->makeBlankLine($boundaryEnd, $token['offset'], $structure);
					$lastVisibleKind = ReportTextLineKind::Blank;
				}
				$isAfterLineBreak = true;
			}
			else
			{
				if (
					$type === self::PARAGRAPH_OPEN
					&& $paragraphCloseEnd !== null
					&& $lastVisibleKind === ReportTextLineKind::Text
				)
				{
					$lines[] = $this->makeBlankLine($paragraphCloseEnd, $token['offset'], $structure);
					$lastVisibleKind = ReportTextLineKind::Blank;
				}
				$isAfterLineBreak = false;
				$paragraphCloseEnd = null;
				if ($maxLines !== null)
				{
					[$structure, $isItemHeadPending] = $this->applyBoundary(
						$tokens,
						$index,
						$structure,
						$isItemHeadPending,
					);
					if (count($structure) > self::MAX_DEPTH)
					{
						return null;
					}
				}
			}

			if ($maxLines !== null && count($lines) > $maxLines + 1)
			{
				return null;
			}

			$boundaryEnd = $token['offset'] + strlen($token['value']);
			if ($type === self::PARAGRAPH_CLOSE)
			{
				$paragraphCloseEnd = $boundaryEnd;
			}
		}

		$line = $this->makeContentLine($tokens, $lineTokens, $structure, $isItemHeadPending);
		if ($line !== null)
		{
			$lines[] = $line;
		}

		$lines = $this->dropTrailingBlankLine($lines);

		return $maxLines !== null && count($lines) > $maxLines ? null : $lines;
	}

	/**
	 * @return array{0: array, 1: bool} the open lists and paragraphs and whether a list item waits for its head
	 */
	private function applyBoundary(array $tokens, int $index, array $structure, bool $isItemHeadPending): array
	{
		switch ($tokens[$index]['type'])
		{
			case self::LIST_OPEN:
				$structure[] = $index;
				$isItemHeadPending = false;

				break;
			case self::PARAGRAPH_OPEN:
				$structure[] = $index;

				break;
			case self::LIST_CLOSE:
				$structure = $this->closeStructure($tokens, $structure, self::LIST_OPEN);
				$isItemHeadPending = false;

				break;
			case self::PARAGRAPH_CLOSE:
				$structure = $this->closeStructure($tokens, $structure, self::PARAGRAPH_OPEN);

				break;
			case self::ITEM_MARKER:
				$isItemHeadPending = $this->isInList($tokens, $structure);

				break;
			default:
				break;
		}

		return [$structure, $isItemHeadPending];
	}

	private function closeStructure(array $tokens, array $structure, string $openType): array
	{
		for ($position = count($structure) - 1; $position >= 0; $position--)
		{
			if ($tokens[$structure[$position]]['type'] === $openType)
			{
				return array_slice($structure, 0, $position);
			}
		}

		return $structure;
	}

	private function isInList(array $tokens, array $structure): bool
	{
		foreach ($structure as $index)
		{
			if ($tokens[$index]['type'] === self::LIST_OPEN)
			{
				return true;
			}
		}

		return false;
	}

	private function makeContentLine(array $tokens, array $lineTokens, array $structure, bool $isItemHead): ?array
	{
		$source = '';
		$hasTag = false;
		foreach ($lineTokens as $index)
		{
			$isTag = $tokens[$index]['type'] === self::TAG;
			$hasTag = $hasTag || $isTag;
			$source .= $isTag ? ' ' : $tokens[$index]['value'];
		}

		$plain = html_entity_decode(strip_tags($source), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$plain = trim((string)preg_replace('/\s+/u', ' ', $plain));
		if ($plain === '' && !$hasTag)
		{
			return null;
		}

		return [
			'kind' => $plain === '' ? ReportTextLineKind::Invisible : ReportTextLineKind::Text,
			'plain' => $plain,
			'tokens' => $lineTokens,
			'start' => 0,
			'end' => 0,
			'structure' => $structure,
			'isItemHead' => $isItemHead,
		];
	}

	private function makeBlankLine(int $start, int $end, array $structure): array
	{
		return [
			'kind' => ReportTextLineKind::Blank,
			'plain' => '',
			'tokens' => [],
			'start' => $start,
			'end' => $end,
			'structure' => $structure,
			'isItemHead' => false,
		];
	}

	/**
	 * Invisible lines following a trailing blank line are kept in the projection.
	 */
	private function dropTrailingBlankLine(array $lines): array
	{
		for ($position = count($lines) - 1; $position >= 0; $position--)
		{
			if ($lines[$position]['kind'] === ReportTextLineKind::Text)
			{
				break;
			}

			if ($lines[$position]['kind'] === ReportTextLineKind::Blank)
			{
				array_splice($lines, $position, 1);

				break;
			}
		}

		return $lines;
	}

	/**
	 * @param list<array{type: string, value: string, offset: int}> $tokens
	 * @return list<ReportTextLine>|null
	 */
	private function buildLines(array $tokens, array $lines): ?array
	{
		$lineOfToken = [];
		foreach ($lines as $lineIndex => $line)
		{
			foreach ($line['tokens'] as $tokenIndex)
			{
				$lineOfToken[$tokenIndex] = $lineIndex;
			}
		}

		$pairs = $this->pairTags($tokens);
		if ($pairs === null)
		{
			return null;
		}

		$multilinePairs = array_values(array_filter(
			$pairs,
			static fn (array $pair): bool => $lineOfToken[$pair[0]] !== $lineOfToken[$pair[1]],
		));
		$multilineOpens = array_fill_keys(array_column($multilinePairs, 0), true);
		$multilineCloses = array_fill_keys(array_column($multilinePairs, 1), true);

		$edgeTokens = [];
		foreach ($lines as $lineIndex => $line)
		{
			[$lines[$lineIndex], $lineEdges] = $this->placeSlice($tokens, $line, $multilineOpens, $multilineCloses);
			$edgeTokens += array_fill_keys($lineEdges, true);
		}

		$containers = array_map(static fn (array $line): array => $line['structure'], $lines);
		$startOnlyContainers = [];
		$endOnlyContainers = [];
		$remainingReferences = self::MAX_CONTAINER_REFERENCES;
		foreach ($containers as $lineContainers)
		{
			$remainingReferences -= count($lineContainers);
			if ($remainingReferences < 0)
			{
				return null;
			}
		}

		foreach ($multilinePairs as [$open, $close])
		{
			$firstLine = $lineOfToken[$open];
			$lastLine = $lineOfToken[$close];
			$remainingReferences -= $lastLine - $firstLine + 1;
			if ($remainingReferences < 0)
			{
				return null;
			}

			if (!isset($edgeTokens[$open]))
			{
				$endOnlyContainers[$firstLine][] = $open;
				$firstLine++;
			}
			if (!isset($edgeTokens[$close]))
			{
				$startOnlyContainers[$lastLine][] = $open;
				$lastLine--;
			}

			for ($lineIndex = $firstLine; $lineIndex <= $lastLine; $lineIndex++)
			{
				$containers[$lineIndex][] = $open;
			}
		}

		$atomicBlocks = $this->findAtomicBlocks($tokens, $pairs, $lineOfToken, count($lines));

		$result = [];
		foreach ($lines as $lineIndex => $line)
		{
			$lineContainers = $containers[$lineIndex];
			$startOnly = $startOnlyContainers[$lineIndex] ?? [];
			$endOnly = $endOnlyContainers[$lineIndex] ?? [];
			$startTags = $this->openingTags($tokens, [...$lineContainers, ...$startOnly]);
			$endTags = $startOnly === [] && $endOnly === []
				? $startTags
				: $this->openingTags($tokens, [...$lineContainers, ...$endOnly])
			;

			$result[] = new ReportTextLine(
				kind: $line['kind'],
				plain: $line['plain'],
				start: $line['start'],
				end: $line['end'],
				containers: $startTags,
				endContainers: $endTags,
				isItemHead: $line['isItemHead'],
				atomicBlock: $atomicBlocks[$lineIndex],
			);
		}

		return $result;
	}

	/**
	 * @param list<array{type: string, value: string, offset: int}> $tokens
	 * @param int[] $indices
	 * @return array<int, string>
	 */
	private function openingTags(array $tokens, array $indices): array
	{
		sort($indices);
		$tags = [];
		foreach ($indices as $index)
		{
			$tags[$index] = rtrim($tokens[$index]['value'], "\r\n");
		}

		return $tags;
	}

	/**
	 * Sets the slice of a line to its markup: the opening tags of containers at its start and the closing ones
	 * at its end are left out, as well as the surrounding whitespace.
	 *
	 * @param list<array{type: string, value: string, offset: int}> $tokens
	 * @return array{0: array, 1: array} the line and the tokens left out of its slice
	 */
	private function placeSlice(array $tokens, array $line, array $multilineOpens, array $multilineCloses): array
	{
		$lineTokens = $line['tokens'];
		$count = count($lineTokens);
		if ($count === 0)
		{
			return [$line, []];
		}

		$first = 0;
		while ($first < $count && $this->isEdgeToken($tokens, $lineTokens[$first], $multilineOpens))
		{
			$first++;
		}

		$last = $count - 1;
		while ($last >= $first && $this->isEdgeToken($tokens, $lineTokens[$last], $multilineCloses))
		{
			$last--;
		}

		$edgeTokens = [...array_slice($lineTokens, 0, $first), ...array_slice($lineTokens, $last + 1)];
		if ($first > $last)
		{
			$lastToken = $tokens[$lineTokens[$count - 1]];
			$position = $first < $count
				? $tokens[$lineTokens[$first]]['offset']
				: $lastToken['offset'] + strlen($lastToken['value']);
			$line['start'] = $position;
			$line['end'] = $position;

			return [$line, $edgeTokens];
		}

		$firstToken = $tokens[$lineTokens[$first]];
		$lastToken = $tokens[$lineTokens[$last]];
		$line['start'] = $firstToken['offset'] + $this->getLeadingSpaceLength($firstToken['value']);
		$line['end']
			= $lastToken['offset']
			+ strlen($lastToken['value'])
			- $this->getTrailingSpaceLength($lastToken['value']);

		return [$line, $edgeTokens];
	}

	private function isEdgeToken(array $tokens, int $index, array $containerTags): bool
	{
		if (isset($containerTags[$index]))
		{
			return true;
		}

		return $tokens[$index]['type'] === self::TEXT && preg_match('/^\s*$/uD', $tokens[$index]['value']) === 1;
	}

	private function getLeadingSpaceLength(string $value): int
	{
		return preg_match('/^\s+/u', $value, $match) === 1 ? strlen($match[0]) : 0;
	}

	private function getTrailingSpaceLength(string $value): int
	{
		return preg_match('/\s+$/uD', $value, $match) === 1 ? strlen($match[0]) : 0;
	}

	/**
	 * @return list<array{0: int, 1: int}>|null indices of the opening and the closing tag, in the order of opening
	 */
	private function pairTags(array $tokens): ?array
	{
		$pairs = [];
		/** @var list<array{0: string, 1: int}> $openTags */
		$openTags = [];
		$openCounts = [];
		foreach ($tokens as $index => $token)
		{
			$tag = $token['type'] === self::TAG ? $this->parseTag($token['value']) : null;
			if ($tag === null)
			{
				continue;
			}

			[$key, $isClosing] = $tag;
			if (!$isClosing)
			{
				if (count($openTags) >= self::MAX_DEPTH)
				{
					return null;
				}

				$openTags[] = [$key, $index];
				$openCounts[$key] = ($openCounts[$key] ?? 0) + 1;

				continue;
			}

			if (empty($openCounts[$key]))
			{
				continue;
			}

			// tags left open inside the pair stay unpaired
			while ($openTags !== [])
			{
				[$openKey, $openIndex] = array_pop($openTags);
				$openCounts[$openKey]--;
				if ($openKey === $key)
				{
					$pairs[] = [$openIndex, $index];

					break;
				}
			}
		}

		usort($pairs, static fn (array $left, array $right): int => $left[0] <=> $right[0]);

		return $pairs;
	}

	/**
	 * @return array{0: string, 1: bool}|null the key of the tag and whether the tag is a closing one
	 */
	private function parseTag(string $tag): ?array
	{
		if (preg_match('~^([\[<])(/?)([a-z][a-z0-9]*)~i', $tag, $match) !== 1)
		{
			return null;
		}

		if ($match[1] === '<' && str_ends_with($tag, '/>'))
		{
			return null;
		}

		return [$match[1] . strtolower($match[3]), $match[2] === '/'];
	}

	/**
	 * @return array<int, int|null>
	 */
	private function findAtomicBlocks(array $tokens, array $pairs, array $lineOfToken, int $lineCount): array
	{
		$blocks = array_fill(0, $lineCount, null);
		$blockCount = 0;
		foreach ($pairs as [$open, $close])
		{
			$tag = $this->parseTag($tokens[$open]['value']);
			if ($tag === null || !in_array($tag[0], self::ATOMIC_TAG_KEYS, true))
			{
				continue;
			}

			$firstLine = $lineOfToken[$open];
			$block = $blocks[$firstLine] ?? ++$blockCount;
			for ($lineIndex = $firstLine; $lineIndex <= $lineOfToken[$close]; $lineIndex++)
			{
				$blocks[$lineIndex] ??= $block;
			}
		}

		return $blocks;
	}
}
