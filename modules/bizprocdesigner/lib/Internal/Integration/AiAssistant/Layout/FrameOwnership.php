<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Layout;

/**
 * Owner of a block covered by several frames, the same rule the editor applies on the canvas. Only holders -
 * frames drawn below the nodes (zOrder < 0) - own blocks. The candidates are the holders whose rectangle contains
 * the whole block ({@see FrameGeometry::containsEntirely}); a candidate containing another candidate yields to the
 * nested one, and among the remaining (partly overlapping) frames the lowest in the stack wins - the smallest
 * zOrder, and on a tie the frame that comes earlier in the template. Stored member lists of collapsed frames claim
 * their blocks before geometry is applied. A block therefore belongs to at most one frame, which is what the
 * forward membership validator requires.
 *
 * Frames drawn above the nodes (zOrder > 0) own nothing; {@see self::assignCovers()} groups the free blocks lying
 * under them by the same nested-then-lower rule.
 *
 * Frames are passed as array{id: string, rect: array{x: int, y: int, width: int, height: int}, zOrder: int,
 * index: int}, where index is the position in the template; block rectangles as array{x, y, width, height}.
 */
final class FrameOwnership
{
	/**
	 * @param list<array{
	 *     id: string,
	 *     rect: array{x: int, y: int, width: int, height: int},
	 *     zOrder: int,
	 *     index: int,
	 * }> $frames
	 * @param array<string, array{x: int, y: int, width: int, height: int}> $blockRects keyed by block id
	 * @param array<string, list<string>> $claimed stored member lists of collapsed frames, keyed by frame id;
	 *     ids absent from $blockRects are ignored, a block listed twice goes to the first list
	 * @return array<string, string> block id => owning frame id; claimed blocks first, then the rest in
	 *     $blockRects order; blocks outside every holder are absent
	 */
	public static function assign(array $frames, array $blockRects, array $claimed = []): array
	{
		$owners = [];
		foreach ($claimed as $frameId => $memberIds)
		{
			foreach ($memberIds as $memberId)
			{
				if (isset($blockRects[$memberId]) && !isset($owners[$memberId]))
				{
					$owners[(string)$memberId] = (string)$frameId;
				}
			}
		}

		$holders = array_values(array_filter($frames, static fn(array $frame): bool => $frame['zOrder'] < 0));
		foreach ($blockRects as $blockId => $blockRect)
		{
			if (isset($owners[$blockId]))
			{
				continue;
			}

			$owner = self::pickOwner($holders, $blockRect);
			if ($owner !== null)
			{
				$owners[(string)$blockId] = $owner;
			}
		}

		return $owners;
	}

	/**
	 * @param list<array{
	 *     id: string,
	 *     rect: array{x: int, y: int, width: int, height: int},
	 *     zOrder: int,
	 *     index: int,
	 * }> $frames
	 * @param array<string, array{x: int, y: int, width: int, height: int}> $blockRects keyed by block id
	 * @param array<string, string> $owned result of {@see self::assign()}: blocks already owned by a holder
	 * @return array<string, string> free block id => raised frame lying over it; other blocks are absent
	 */
	public static function assignCovers(array $frames, array $blockRects, array $owned): array
	{
		$covers = array_values(array_filter($frames, static fn(array $frame): bool => $frame['zOrder'] > 0));
		$result = [];
		foreach ($blockRects as $blockId => $blockRect)
		{
			if (isset($owned[$blockId]))
			{
				continue;
			}

			$cover = self::pickOwner($covers, $blockRect);
			if ($cover !== null)
			{
				$result[(string)$blockId] = $cover;
			}
		}

		return $result;
	}

	/**
	 * @param list<array{
	 *     id: string,
	 *     rect: array{x: int, y: int, width: int, height: int},
	 *     zOrder: int,
	 *     index: int,
	 * }> $frames
	 * @param array{x: int, y: int, width: int, height: int} $blockRect
	 */
	private static function pickOwner(array $frames, array $blockRect): ?string
	{
		$candidates = array_values(array_filter(
			$frames,
			static fn(array $frame): bool => FrameGeometry::containsEntirely(
				$frame['rect'],
				$blockRect['x'],
				$blockRect['y'],
				$blockRect['width'],
				$blockRect['height'],
			),
		));

		$owner = null;
		foreach ($candidates as $candidate)
		{
			if (self::containsAnotherCandidate($candidate, $candidates))
			{
				continue;
			}

			if ($owner === null || self::isBelow($candidate, $owner))
			{
				$owner = $candidate;
			}
		}

		return $owner['id'] ?? null;
	}

	/**
	 * A candidate yields to a candidate nested in it. Frames with the same rectangle contain each other and are
	 * both kept, the stack order decides between them.
	 *
	 * @param array{id: string, rect: array{x: int, y: int, width: int, height: int}} $candidate
	 * @param list<array{id: string, rect: array{x: int, y: int, width: int, height: int}}> $candidates
	 */
	private static function containsAnotherCandidate(array $candidate, array $candidates): bool
	{
		foreach ($candidates as $other)
		{
			if ($other['id'] === $candidate['id'])
			{
				continue;
			}

			if (
				self::containsRect($candidate['rect'], $other['rect'])
				&& !self::containsRect($other['rect'], $candidate['rect'])
			)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array{x: int, y: int, width: int, height: int} $outer
	 * @param array{x: int, y: int, width: int, height: int} $inner
	 */
	private static function containsRect(array $outer, array $inner): bool
	{
		return FrameGeometry::containsEntirely($outer, $inner['x'], $inner['y'], $inner['width'], $inner['height']);
	}

	/**
	 * @param array{zOrder: int, index: int} $frame
	 * @param array{zOrder: int, index: int} $current
	 */
	private static function isBelow(array $frame, array $current): bool
	{
		if ($frame['zOrder'] !== $current['zOrder'])
		{
			return $frame['zOrder'] < $current['zOrder'];
		}

		return $frame['index'] < $current['index'];
	}
}
