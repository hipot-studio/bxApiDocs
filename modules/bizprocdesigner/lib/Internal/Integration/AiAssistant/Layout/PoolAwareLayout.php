<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Layout;

use Bitrix\Bizproc\Internal\AI\Agent\Generator\TemplateBuilder\ActivityRegistry;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity\AgentBlock;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity\AgentBlockCollection;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity\AgentConnectionCollection;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity\NewPoolTemplate;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity\PoolSnapshot;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Validator\FrameBlockMatcher;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Validator\PoolBlockMatcher;

/**
 * Positions of an agent graph with the pools of the bound graph pinned - the single position function of the
 * forward converter and the post-layout frame checker, so the geometry that is checked is the one persisted.
 *
 * A pool and the saved lane members keep their saved coordinates; everything else is laid out by
 * {@see TopologyLayoutEngine}. When a free block or a frame of free blocks touches a pool grown by
 * {@see self::CLEARANCE}, the whole free part moves down by one offset to lie below the lowest pool.
 *
 * A pool the agent adds (marked {@see AgentBlock::$authoredPool} by the validator) is neither laid out nor part of
 * the free part. The new pools come last, stacked in graph order below everything occupied, sized by
 * {@see NewPoolTemplate}, so a new pool overlaps nothing. Without restored and new pools the result is the engine's
 * own.
 */
final class PoolAwareLayout
{
	/**
	 * Gap between the lowest pool and the top of the moved free part, the frames of free blocks included.
	 */
	public const CLEARANCE = 2 * FrameGeometry::PADDING;

	/**
	 * Top-left corner of the first new pool when nothing else is occupied - the topology engine start point.
	 */
	public const NEW_POOL_START_X = 100;
	public const NEW_POOL_START_Y = 200;

	private readonly TopologyLayoutEngine $engine;
	private readonly ActivityRegistry $registry;
	private ?NewPoolTemplate $newPoolTemplate;

	public function __construct(
		?TopologyLayoutEngine $engine = null,
		?ActivityRegistry $registry = null,
		?NewPoolTemplate $newPoolTemplate = null,
	)
	{
		$this->engine = $engine ?? new TopologyLayoutEngine();
		$this->registry = $registry ?? new ActivityRegistry();
		$this->newPoolTemplate = $newPoolTemplate;
	}

	/**
	 * @param array<string, PoolSnapshot> $pools snapshots of the bound graph keyed by the pool id
	 * @return array<string, array{x: int, y: int}> keyed by the raw agent block id
	 */
	public function compute(
		AgentBlockCollection $blocks,
		AgentConnectionCollection $connections,
		array $pools = [],
	): array
	{
		$pools = $this->prunedPools($blocks, $pools);
		$newPoolIds = $this->newPoolIds($blocks, $pools);
		if ($pools === [] && $newPoolIds === [])
		{
			return $this->engine->compute($blocks, $connections);
		}

		$positions = $this->engine->compute(
			$this->blocksExcept($blocks, $pools + $newPoolIds),
			$this->connectionsExcept($connections, $pools + $newPoolIds),
		);

		foreach ($pools as $poolId => $pool)
		{
			$rect = $pool->rect();
			$positions[$poolId] = ['x' => $rect['x'], 'y' => $rect['y']];
		}

		$pinnedIds = $this->pinLaneMembers($positions, $blocks, $pools);
		$freeBlocks = $this->blocksExcept($blocks, $pools + $pinnedIds + $newPoolIds);
		if ($pools !== [])
		{
			$this->moveFreeBlocksBelowPools($positions, $freeBlocks, $pools);
		}

		if ($newPoolIds !== [])
		{
			$this->placeNewPools($positions, $blocks, $pools, $newPoolIds);
		}

		return $positions;
	}

	/**
	 * Pools whose block the agent sent, with the ids of the blocks it no longer has struck out of the lanes.
	 *
	 * @param array<string, PoolSnapshot> $pools
	 * @return array<string, PoolSnapshot>
	 */
	public function prunedPools(AgentBlockCollection $blocks, array $pools): array
	{
		if ($pools === [])
		{
			return [];
		}

		$blocksById = self::indexById($blocks);
		$presentIds = array_fill_keys(array_keys($blocksById), true);
		$pruned = [];

		foreach ($pools as $poolId => $pool)
		{
			$block = $blocksById[(string)$poolId] ?? null;
			if ($block === null || !PoolBlockMatcher::matches($block->type))
			{
				continue;
			}

			$pruned[$poolId] = $pool->withLanesPrunedTo($presentIds);
		}

		return $pruned;
	}

	/**
	 * Pools of the written graph: the restored ones ({@see self::prunedPools()}) followed by the pools the agent
	 * adds, each built from {@see NewPoolTemplate} at its laid out position. This is the pool input of
	 * {@see self::memberRects()} for the converter and the frame checker.
	 *
	 * @param array<string, array{x: int, y: int}> $positions {@see self::compute()}
	 * @param array<string, PoolSnapshot> $pools snapshots of the bound graph keyed by the pool id
	 * @return array<string, PoolSnapshot>
	 */
	public function placedPools(AgentBlockCollection $blocks, array $positions, array $pools): array
	{
		$placed = $this->prunedPools($blocks, $pools);

		foreach ($this->newPoolIds($blocks, $placed) as $poolId => $_)
		{
			if (isset($positions[$poolId]))
			{
				$placed[$poolId] = PoolSnapshot::forNewPool(
					(string)$poolId,
					$positions[$poolId],
					$this->newPoolTemplate(),
				);
			}
		}

		return $placed;
	}

	/**
	 * Rectangles of frame members in layout space - the single member geometry of the forward converter and the
	 * post-layout frame checker. A pool keeps its rectangle - the saved one, or the template one for a new pool;
	 * any other member is its position sized by its widget type ({@see AgentBlockGeometry::measure}). Members with
	 * an unknown position or block are skipped.
	 *
	 * @param list<string> $memberIds raw agent block ids
	 * @param array<string, array{x: int, y: int}> $positions {@see self::compute()}
	 * @param array<string, AgentBlock> $blocksById
	 * @param array<string, PoolSnapshot> $pools {@see self::placedPools()}
	 * @return list<array{x: int, y: int, width: int, height: int}>
	 */
	public function memberRects(array $memberIds, array $positions, array $blocksById, array $pools): array
	{
		$memberRects = [];
		foreach ($memberIds as $memberId)
		{
			if (!isset($positions[$memberId], $blocksById[$memberId]))
			{
				continue;
			}

			if (isset($pools[$memberId]))
			{
				$memberRects[] = $pools[$memberId]->rect();

				continue;
			}

			$size = AgentBlockGeometry::measure($blocksById[$memberId], $this->registry);
			$memberRects[] = [
				'x' => $positions[$memberId]['x'],
				'y' => $positions[$memberId]['y'],
				'width' => $size['width'],
				'height' => $size['height'],
			];
		}

		return $memberRects;
	}

	/**
	 * Ids of the pools the agent adds, in graph order: blocks the validator marked as a new pool, unless a restored
	 * pool already stands under the id.
	 *
	 * @param array<string, PoolSnapshot> $pools {@see self::prunedPools()}
	 * @return array<string, true>
	 */
	private function newPoolIds(AgentBlockCollection $blocks, array $pools): array
	{
		$newPoolIds = [];
		foreach (self::indexById($blocks) as $id => $block)
		{
			if ($block->authoredPool && PoolBlockMatcher::matches($block->type) && !isset($pools[$id]))
			{
				$newPoolIds[$id] = true;
			}
		}

		return $newPoolIds;
	}

	/**
	 * Stacks the new pools in graph order below everything occupied: the left edge is the leftmost occupied
	 * rectangle, the first pool stands {@see self::CLEARANCE} below the lowest one and each next pool the same gap
	 * below the previous.
	 *
	 * @param array<string, array{x: int, y: int}> $positions
	 * @param array<string, PoolSnapshot> $pools {@see self::prunedPools()}
	 * @param array<string, true> $newPoolIds
	 */
	private function placeNewPools(
		array &$positions,
		AgentBlockCollection $blocks,
		array $pools,
		array $newPoolIds,
	): void
	{
		$occupiedRects = $this->occupiedRects($positions, $blocks, $pools, $newPoolIds);
		$x = self::NEW_POOL_START_X;
		$y = self::NEW_POOL_START_Y;
		if ($occupiedRects !== [])
		{
			$x = min(array_column($occupiedRects, 'x'));
			$y = max(array_map(
				static fn (array $rect): int => $rect['y'] + $rect['height'],
				$occupiedRects,
			)) + self::CLEARANCE;
		}

		$height = $this->newPoolTemplate()->height;
		foreach ($newPoolIds as $poolId => $_)
		{
			$positions[$poolId] = ['x' => $x, 'y' => $y];
			$y += $height + self::CLEARANCE;
		}
	}

	/**
	 * Rectangles of everything placed but the new pools: each restored pool, each placed block sized by its widget
	 * type, and each frame as the converter persists it over its members ({@see self::memberRects()}) - the frames
	 * of the moved free part and any frame over a pool or a lane member alike.
	 *
	 * @param array<string, array{x: int, y: int}> $positions
	 * @param array<string, PoolSnapshot> $pools {@see self::prunedPools()}
	 * @param array<string, true> $newPoolIds
	 * @return list<array{x: int, y: int, width: int, height: int}>
	 */
	private function occupiedRects(
		array $positions,
		AgentBlockCollection $blocks,
		array $pools,
		array $newPoolIds,
	): array
	{
		$blocksById = self::indexById($blocks);
		$rects = [];

		foreach ($blocksById as $id => $block)
		{
			if (isset($newPoolIds[$id]))
			{
				continue;
			}

			if (isset($pools[$id]))
			{
				$rects[] = $pools[$id]->rect();
			}
			elseif (FrameBlockMatcher::matches($block->type, $block->presetId))
			{
				$memberRects = $this->memberRects($block->memberBlockIds, $positions, $blocksById, $pools);
				if ($memberRects !== [])
				{
					$rects[] = FrameGeometry::boundingBox($memberRects);
				}
			}
			elseif (isset($positions[$id]))
			{
				$rects[] = $positions[$id] + AgentBlockGeometry::measure($block, $this->registry);
			}
		}

		return $rects;
	}

	private function newPoolTemplate(): NewPoolTemplate
	{
		return $this->newPoolTemplate ??= NewPoolTemplate::resolve();
	}

	/**
	 * @param array<string, array{x: int, y: int}> $positions
	 * @param array<string, PoolSnapshot> $pools
	 * @return array<string, true> ids of the pinned lane members
	 */
	private function pinLaneMembers(array &$positions, AgentBlockCollection $blocks, array $pools): array
	{
		$pinnedIds = [];
		$blocksById = self::indexById($blocks);

		foreach ($pools as $pool)
		{
			foreach ($pool->laneMemberIds() as $memberId)
			{
				$savedPosition = $pool->memberPositions[$memberId] ?? null;
				if (isset($pinnedIds[$memberId]) || isset($pools[$memberId]) || !is_array($savedPosition))
				{
					continue;
				}

				$block = $blocksById[$memberId] ?? null;
				if ($block === null || FrameBlockMatcher::matches($block->type, $block->presetId))
				{
					continue;
				}

				$positions[$memberId] = ['x' => (int)$savedPosition['x'], 'y' => (int)$savedPosition['y']];
				$pinnedIds[$memberId] = true;
			}
		}

		return $pinnedIds;
	}

	/**
	 * @param array<string, array{x: int, y: int}> $positions
	 * @param array<string, PoolSnapshot> $pools
	 */
	private function moveFreeBlocksBelowPools(array &$positions, AgentBlockCollection $freeBlocks, array $pools): void
	{
		$clearRects = array_map(
			static fn (PoolSnapshot $pool): array => self::inflate($pool->rect(), self::CLEARANCE),
			$pools,
		);

		$intersects = false;
		$freeTop = null;
		foreach ($this->freePartRects($positions, $freeBlocks, $pools) as $rect)
		{
			$freeTop = $freeTop === null ? $rect['y'] : min($freeTop, $rect['y']);
			foreach ($clearRects as $clearRect)
			{
				$intersects = $intersects || FrameGeometry::rectsOverlap($rect, $clearRect);
			}
		}

		if (!$intersects)
		{
			return;
		}

		$poolsBottom = max(array_map(
			static fn (PoolSnapshot $pool): int => $pool->rect()['y'] + $pool->rect()['height'],
			$pools,
		));
		$dy = $poolsBottom + self::CLEARANCE - $freeTop;

		foreach ($freeBlocks as $block)
		{
			if (isset($positions[$block->id]))
			{
				$positions[$block->id]['y'] += $dy;
			}
		}
	}

	/**
	 * Rectangles the free part occupies: each placed free block sized by its widget type, and each frame as the
	 * converter persists it over its free members ({@see self::memberRects}, {@see FrameGeometry::boundingBox}) -
	 * a frame is grown by padding and up to {@see FrameGeometry::MIN_HEIGHT}, so it reaches further than its
	 * members. A frame member outside the free part does not move with it and is left out.
	 *
	 * @param array<string, array{x: int, y: int}> $positions
	 * @param array<string, PoolSnapshot> $pools
	 * @return list<array{x: int, y: int, width: int, height: int}>
	 */
	private function freePartRects(array $positions, AgentBlockCollection $freeBlocks, array $pools): array
	{
		$blocksById = self::indexById($freeBlocks);
		$freeMemberIds = [];
		$frames = [];
		$rects = [];

		foreach ($blocksById as $id => $block)
		{
			if (FrameBlockMatcher::matches($block->type, $block->presetId))
			{
				$frames[] = $block;
			}
			elseif (isset($positions[$id]))
			{
				$freeMemberIds[$id] = true;
				$rects[] = $positions[$id] + AgentBlockGeometry::measure($block, $this->registry);
			}
		}

		foreach ($frames as $frame)
		{
			$memberIds = array_values(array_filter(
				$frame->memberBlockIds,
				static fn (string $memberId): bool => isset($freeMemberIds[$memberId]),
			));
			if ($memberIds !== [])
			{
				$rects[] = FrameGeometry::boundingBox($this->memberRects($memberIds, $positions, $blocksById, $pools));
			}
		}

		return $rects;
	}

	/**
	 * @param array<string, mixed> $excludedIds
	 */
	private function blocksExcept(AgentBlockCollection $blocks, array $excludedIds): AgentBlockCollection
	{
		$kept = new AgentBlockCollection();
		foreach ($blocks as $block)
		{
			if (!isset($excludedIds[$block->id]))
			{
				$kept->add($block);
			}
		}

		return $kept;
	}

	/**
	 * @param array<string, mixed> $excludedIds
	 */
	private function connectionsExcept(
		AgentConnectionCollection $connections,
		array $excludedIds,
	): AgentConnectionCollection
	{
		$kept = new AgentConnectionCollection();
		foreach ($connections as $connection)
		{
			if (
				!isset($excludedIds[$connection->sourceBlockId])
				&& !isset($excludedIds[$connection->destinationBlockId])
			)
			{
				$kept->add($connection);
			}
		}

		return $kept;
	}

	/**
	 * The first block under each id, as {@see AgentBlockCollection::getById()} answers it.
	 *
	 * @return array<string, AgentBlock>
	 */
	private static function indexById(AgentBlockCollection $blocks): array
	{
		$blocksById = [];
		foreach ($blocks as $block)
		{
			$blocksById[(string)$block->id] ??= $block;
		}

		return $blocksById;
	}

	/**
	 * @param array{x: int, y: int, width: int, height: int} $rect
	 * @return array{x: int, y: int, width: int, height: int}
	 */
	private static function inflate(array $rect, int $margin): array
	{
		return [
			'x' => $rect['x'] - $margin,
			'y' => $rect['y'] - $margin,
			'width' => $rect['width'] + 2 * $margin,
			'height' => $rect['height'] + 2 * $margin,
		];
	}
}
