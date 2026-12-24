<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Internal\Service\ReportText;

/**
 * Restores the markup of a work report edited as plain text: a line the person did not touch gets back its markup
 * and its place in a list, a paragraph or a tag spanning lines, a changed or a new line is saved as typed.
 * The base is the marked up text the plain text was made of.
 */
final class ReportTextMarkupMerger
{
	public const MAX_LINES = 500;
	public const MAX_LENGTH = 65536;

	// An attachment stays in place after its previous line, before its next one, or follows the next line
	private const AFTER_PREVIOUS = 'afterPrevious';
	private const BEFORE_NEXT = 'beforeNext';
	private const AFTER_NEXT = 'afterNext';

	public function __construct(private readonly ReportTextLineProjector $projector)
	{
	}

	/**
	 * Returns the text of the field with the markup of its untouched lines taken from the base.
	 *
	 * @param string $baseReportText the marked up text the text of the field was made of
	 * @param string $reportText the text of the field as the person left it
	 * @return string
	 */
	public function merge(string $baseReportText, string $reportText): string
	{
		if (
			strlen($baseReportText) > self::MAX_LENGTH * 4
			|| strlen($reportText) > self::MAX_LENGTH * 4
			|| mb_strlen($baseReportText) > self::MAX_LENGTH
			|| mb_strlen($reportText) > self::MAX_LENGTH
		)
		{
			return $reportText;
		}

		$baseLines = $this->projector->project($baseReportText, self::MAX_LINES);
		if ($baseLines === null)
		{
			return $reportText;
		}

		$fieldLines = $this->projector->project($reportText, self::MAX_LINES);
		if ($fieldLines === null)
		{
			return $reportText;
		}

		if (!$this->hasMarkup($baseReportText, $baseLines))
		{
			return $reportText;
		}

		$fieldPlain = $this->joinPlain($fieldLines);
		if ($this->joinPlain($baseLines) === $fieldPlain)
		{
			return $baseReportText;
		}

		$segments = $this->arrangeSegments($baseReportText, $baseLines, $reportText, $fieldLines);
		// A slice of the base between two kept lines may hold a blank line the projection had folded away
		foreach ([true, false] as $isVerbatim)
		{
			$merged = $this->compose($baseReportText, $baseLines, $segments, $isVerbatim);
			if ($merged !== null && $this->projector->toPlain($merged) === $fieldPlain)
			{
				return $merged;
			}
		}

		return $reportText;
	}

	/**
	 * @param list<ReportTextLine> $lines
	 */
	private function hasMarkup(string $text, array $lines): bool
	{
		foreach ($lines as $line)
		{
			if (
				$line->kind === ReportTextLineKind::Invisible
				|| $line->containers !== []
				|| $line->isItemHead
			)
			{
				return true;
			}

			$isMarkedUp = $this->normalizeSpaces($this->slice($text, $line)) !== $line->plain;
			if ($line->kind === ReportTextLineKind::Text && $isMarkedUp)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<ReportTextLine> $lines
	 */
	private function joinPlain(array $lines): string
	{
		$plainLines = [];
		foreach ($lines as $line)
		{
			if ($line->kind !== ReportTextLineKind::Invisible)
			{
				$plainLines[] = $line->plain;
			}
		}

		return implode("\n", $plainLines);
	}

	/**
	 * Puts the kept lines of the base and the new lines of the field in the order of the field. A kept line is
	 * given by its index in the base, a new line by its text as typed.
	 *
	 * @param list<ReportTextLine> $baseLines
	 * @param list<ReportTextLine> $fieldLines
	 * @return list<int|array{text: string, kind: ReportTextLineKind}> base line indices and lines of the field
	 */
	private function arrangeSegments(string $baseText, array $baseLines, string $fieldText, array $fieldLines): array
	{
		$matches = $this->matchLines($baseText, $baseLines, $fieldLines);
		$matches = $this->keepWholeAtomicBlocks($baseLines, $matches);
		$placements = $this->placeInvisibleLines($baseLines, $matches);

		$attachedAfter = [];
		foreach ($placements as $index => [$placement, $anchor])
		{
			if ($placement === self::AFTER_NEXT)
			{
				$attachedAfter[$anchor][] = $index;
			}
		}

		$segments = [];
		$previousBase = -1;
		$previousField = -1;
		$matches[count($baseLines)] = count($fieldLines);
		foreach ($matches as $baseIndex => $fieldIndex)
		{
			$beforeNext = [];
			for ($index = $previousBase + 1; $index < $baseIndex; $index++)
			{
				$placement = $placements[$index][0] ?? null;
				if ($placement === self::AFTER_PREVIOUS)
				{
					$segments[] = $index;
				}
				elseif ($placement === self::BEFORE_NEXT)
				{
					$beforeNext[] = $index;
				}
			}

			for ($index = $previousField + 1; $index < $fieldIndex; $index++)
			{
				$line = $fieldLines[$index];
				$segments[] = ['text' => $this->slice($fieldText, $line), 'kind' => $line->kind];
			}
			array_push($segments, ...$beforeNext);

			if ($baseIndex < count($baseLines))
			{
				$segments[] = $baseIndex;
				array_push($segments, ...($attachedAfter[$baseIndex] ?? []));
			}

			$previousBase = $baseIndex;
			$previousField = $fieldIndex;
		}

		return $segments;
	}

	/**
	 * Matches the visible lines of the base and the field as their longest common subsequence, the earliest
	 * of equal variants. A text repeated in the base with another markup is not matched when the field repeats
	 * it another number of times.
	 *
	 * @param list<ReportTextLine> $baseLines
	 * @param list<ReportTextLine> $fieldLines
	 * @return array<int, int> indices of the base lines and the field lines they keep, in order
	 */
	private function matchLines(string $baseText, array $baseLines, array $fieldLines): array
	{
		$ambiguousTexts = $this->findAmbiguousTexts($baseText, $baseLines, $fieldLines);
		[$baseIndices, $baseKeys] = $this->makeMatchKeys($baseLines, $ambiguousTexts);
		[$fieldIndices, $fieldKeys] = $this->makeMatchKeys($fieldLines, []);

		$baseCount = count($baseKeys);
		$fieldCount = count($fieldKeys);
		$lengths = array_fill(0, $baseCount + 1, array_fill(0, $fieldCount + 1, 0));
		for ($i = $baseCount - 1; $i >= 0; $i--)
		{
			for ($j = $fieldCount - 1; $j >= 0; $j--)
			{
				$lengths[$i][$j] = $this->isSameKey($baseKeys[$i], $fieldKeys[$j])
					? $lengths[$i + 1][$j + 1] + 1
					: max($lengths[$i + 1][$j], $lengths[$i][$j + 1]);
			}
		}

		$matches = [];
		$i = 0;
		$j = 0;
		while ($i < $baseCount && $j < $fieldCount)
		{
			if ($this->isSameKey($baseKeys[$i], $fieldKeys[$j]) && $lengths[$i][$j] === $lengths[$i + 1][$j + 1] + 1)
			{
				$matches[$baseIndices[$i]] = $fieldIndices[$j];
				$i++;
				$j++;
			}
			elseif ($lengths[$i][$j + 1] >= $lengths[$i + 1][$j])
			{
				$j++;
			}
			else
			{
				$i++;
			}
		}

		return $matches;
	}

	private function isSameKey(?string $baseKey, ?string $fieldKey): bool
	{
		return $baseKey !== null && $baseKey === $fieldKey;
	}

	/**
	 * @param list<ReportTextLine> $lines
	 * @param array<string, true> $ambiguousTexts
	 * @return array{0: list<int>, 1: list<string|null>} indices of the visible lines and their keys
	 */
	private function makeMatchKeys(array $lines, array $ambiguousTexts): array
	{
		$indices = [];
		$keys = [];
		foreach ($lines as $index => $line)
		{
			if ($line->kind === ReportTextLineKind::Invisible)
			{
				continue;
			}

			$indices[] = $index;
			if ($line->kind === ReportTextLineKind::Blank)
			{
				$keys[] = '';
			}
			else
			{
				$keys[] = isset($ambiguousTexts[$line->plain]) ? null : "\t" . $line->plain;
			}
		}

		return [$indices, $keys];
	}

	/**
	 * @param list<ReportTextLine> $baseLines
	 * @param list<ReportTextLine> $fieldLines
	 * @return array<string, true>
	 */
	private function findAmbiguousTexts(string $baseText, array $baseLines, array $fieldLines): array
	{
		$markups = [];
		$baseCounts = [];
		foreach ($baseLines as $line)
		{
			if ($line->kind === ReportTextLineKind::Text)
			{
				$markup = [$this->slice($baseText, $line), $line->isItemHead ? '*' : '', ...$line->containers];
				$markups[$line->plain][implode("\n", $markup)] = true;
				$baseCounts[$line->plain] = ($baseCounts[$line->plain] ?? 0) + 1;
			}
		}

		$fieldCounts = [];
		foreach ($fieldLines as $line)
		{
			if ($line->kind === ReportTextLineKind::Text)
			{
				$fieldCounts[$line->plain] = ($fieldCounts[$line->plain] ?? 0) + 1;
			}
		}

		$ambiguousTexts = [];
		foreach ($markups as $plain => $variants)
		{
			if (count($variants) > 1 && $baseCounts[$plain] !== ($fieldCounts[$plain] ?? 0))
			{
				$ambiguousTexts[(string)$plain] = true;
			}
		}

		return $ambiguousTexts;
	}

	/**
	 * A table or a code block is kept only when all its lines are kept in a row, otherwise the field gives
	 * its lines as typed.
	 *
	 * @param list<ReportTextLine> $baseLines
	 * @param array<int, int> $matches
	 * @return array<int, int>
	 */
	private function keepWholeAtomicBlocks(array $baseLines, array $matches): array
	{
		$blocks = [];
		foreach ($baseLines as $index => $line)
		{
			if ($line->atomicBlock !== null && $line->kind !== ReportTextLineKind::Invisible)
			{
				$blocks[$line->atomicBlock][] = $index;
			}
		}

		foreach ($blocks as $indices)
		{
			$isKept = true;
			$expectedField = null;
			foreach ($indices as $index)
			{
				$fieldIndex = $matches[$index] ?? null;
				if ($fieldIndex === null || ($expectedField !== null && $fieldIndex !== $expectedField))
				{
					$isKept = false;

					break;
				}
				$expectedField = $fieldIndex + 1;
			}

			if (!$isKept)
			{
				foreach ($indices as $index)
				{
					unset($matches[$index]);
				}
			}
		}

		return $matches;
	}

	/**
	 * A line of markup only stays while one of its neighbour lines of text is kept, a line of a table or a code
	 * block stays with the block.
	 *
	 * @param list<ReportTextLine> $baseLines
	 * @param array<int, int> $matches
	 * @return array<int, array{0: string, 1: int|null}> the placement of a kept line and the line it follows
	 */
	private function placeInvisibleLines(array $baseLines, array $matches): array
	{
		$blockStarts = [];
		foreach ($baseLines as $index => $line)
		{
			if ($line->atomicBlock !== null && $line->kind !== ReportTextLineKind::Invisible)
			{
				$blockStarts[$line->atomicBlock] ??= $index;
			}
		}

		$placements = [];
		foreach ($baseLines as $index => $line)
		{
			if ($line->kind !== ReportTextLineKind::Invisible)
			{
				continue;
			}

			$blockStart = $line->atomicBlock === null ? null : ($blockStarts[$line->atomicBlock] ?? null);
			if ($blockStart !== null)
			{
				if (isset($matches[$blockStart]))
				{
					$placements[$index] = [$index < $blockStart ? self::BEFORE_NEXT : self::AFTER_PREVIOUS, null];
				}

				continue;
			}

			$previous = $this->findTextLine($baseLines, $index, -1);
			$next = $this->findTextLine($baseLines, $index, 1);
			if ($previous !== null && isset($matches[$previous]))
			{
				$placements[$index] = [self::AFTER_PREVIOUS, null];
			}
			elseif ($next !== null && isset($matches[$next]))
			{
				$placements[$index] = $previous === null ? [self::BEFORE_NEXT, null] : [self::AFTER_NEXT, $next];
			}
		}

		return $placements;
	}

	/**
	 * @param list<ReportTextLine> $lines
	 */
	private function findTextLine(array $lines, int $index, int $step): ?int
	{
		for ($index += $step; isset($lines[$index]); $index += $step)
		{
			if ($lines[$index]->kind === ReportTextLineKind::Text)
			{
				return $index;
			}
		}

		return null;
	}

	/**
	 * Writes the segments: a run of kept lines that follow each other in the base is its slice of the base,
	 * the containers around the runs are closed and opened again where the context changes.
	 *
	 * @param list<ReportTextLine> $baseLines
	 * @param list<int|array{text: string, kind: ReportTextLineKind}> $segments
	 */
	private function compose(string $baseText, array $baseLines, array $segments, bool $isVerbatim): ?string
	{
		$itemHeads = $this->findItemHeads($baseLines);
		$result = '';
		$openTags = [];
		$openItemHead = null;
		$previousKind = null;
		$count = count($segments);

		for ($position = 0; $position < $count; $position++)
		{
			$segment = $segments[$position];
			if (is_array($segment))
			{
				$context = [];
				$endContext = [];
				$text = $segment['text'];
				$isItemHead = false;
				$openItemHead = null;
				$lastKind = $segment['kind'];
			}
			else
			{
				$line = $baseLines[$segment];
				$itemHead = $itemHeads[$segment];
				$isLifted = !$line->isItemHead && $itemHead !== null && $itemHead !== $openItemHead;
				$last = $segment;
				while (
					!$isLifted
					&& ($segments[$position + 1] ?? null) === $last + 1
					&& ($isVerbatim || $this->isSameAtomicBlock($line, $baseLines[$last + 1]))
				)
				{
					$last++;
					$position++;
				}

				$lastLine = $baseLines[$last];
				$context = $line->containers;
				$endContext = $lastLine->endContainers;
				if ($isLifted)
				{
					$context = $this->removeInnermostList($context);
					$endContext = $this->removeInnermostList($endContext);
				}
				$text = substr($baseText, $line->start, $lastLine->end - $line->start);
				$isItemHead = $line->isItemHead;
				$openItemHead = $isLifted ? null : $itemHeads[$last];
				$lastKind = $lastLine->kind;
			}

			$common = $this->countCommonTags($openTags, $context);
			$result .= $this->closeTags(array_slice($openTags, $common));
			$openingTags = array_slice($context, $common);
			$isListContinued = $isItemHead && $openingTags === [] && $previousKind !== ReportTextLineKind::Blank;
			if ($previousKind !== null && !$isListContinued)
			{
				$result .= "\n";
			}
			$result .= implode('', $openingTags) . ($isItemHead ? '[*]' : '') . $text;
			if (strlen($result) > self::MAX_LENGTH * 4)
			{
				return null;
			}

			$openTags = $endContext;
			$previousKind = $lastKind;
		}

		$result .= $this->closeTags($openTags);

		return strlen($result) > self::MAX_LENGTH * 4 ? null : $result;
	}

	private function isSameAtomicBlock(ReportTextLine $line, ReportTextLine $nextLine): bool
	{
		return $line->atomicBlock !== null && $line->atomicBlock === $nextLine->atomicBlock;
	}

	/**
	 * Finds the first line of the list item each line of the base belongs to.
	 *
	 * @param list<ReportTextLine> $lines
	 * @return array<int, int|null>
	 */
	private function findItemHeads(array $lines): array
	{
		$heads = [];
		$headByList = [];
		foreach ($lines as $index => $line)
		{
			$listId = $this->findInnermostList($line->containers);
			if ($listId === null)
			{
				$heads[$index] = null;

				continue;
			}

			if ($line->isItemHead)
			{
				$headByList[$listId] = $index;
			}
			$heads[$index] = $headByList[$listId] ?? null;
		}

		return $heads;
	}

	/**
	 * @param array<int, string> $containers
	 * @return array<int, string>
	 */
	private function removeInnermostList(array $containers): array
	{
		$listId = $this->findInnermostList($containers);
		if ($listId !== null)
		{
			unset($containers[$listId]);
		}

		return $containers;
	}

	/**
	 * @param array<int, string> $containers
	 */
	private function findInnermostList(array $containers): ?int
	{
		foreach (array_reverse($containers, true) as $id => $tag)
		{
			if ($this->isListTag($tag))
			{
				return $id;
			}
		}

		return null;
	}

	private function isListTag(string $tag): bool
	{
		return preg_match('/^\[list\b/i', $tag) === 1;
	}

	/**
	 * @param array<int, string> $openTags
	 * @param array<int, string> $context
	 */
	private function countCommonTags(array $openTags, array $context): int
	{
		$common = 0;
		$openIds = array_keys($openTags);
		$contextIds = array_keys($context);
		while (isset($openIds[$common], $contextIds[$common]))
		{
			$openId = $openIds[$common];
			$contextId = $contextIds[$common];
			$tag = $openTags[$openId];
			if ($tag !== $context[$contextId] || ($openId !== $contextId && $this->isListTag($tag)))
			{
				break;
			}

			$common++;
		}

		return $common;
	}

	/**
	 * @param array<int, string> $openingTags
	 */
	private function closeTags(array $openingTags): string
	{
		$closingTags = '';
		foreach (array_reverse($openingTags) as $tag)
		{
			if (preg_match('~^([\[<])([a-z][a-z0-9]*)~i', $tag, $match) === 1)
			{
				$closingTags .= $match[1] === '[' ? "[/{$match[2]}]" : "</{$match[2]}>";
			}
		}

		return $closingTags;
	}

	private function slice(string $text, ReportTextLine $line): string
	{
		return substr($text, $line->start, $line->end - $line->start);
	}

	private function normalizeSpaces(string $text): string
	{
		return trim((string)preg_replace('/\s+/u', ' ', $text));
	}
}
