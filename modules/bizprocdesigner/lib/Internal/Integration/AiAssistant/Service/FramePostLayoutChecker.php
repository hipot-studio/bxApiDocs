<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Service;

use Bitrix\Bizproc\Internal\AI\Agent\Generator\TemplateBuilder\ActivityRegistry;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity\AgentBlock;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity\AgentBlockCollection;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity\AgentConnectionCollection;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity\NewPoolTemplate;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity\PoolSnapshot;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Enum\GraphErrorCode;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Error\GraphError;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Layout\AgentBlockGeometry;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Layout\FrameGeometry;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Layout\PoolAwareLayout;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Layout\TopologyLayoutEngine;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Validator\FrameBlockMatcher;
use Bitrix\Main\Result;

/**
 * Stateless post-layout geometric check of frame overlays (ALG-03), shared by the REST write-path
 * (template.draft.add) and its dry-run (template.validate) so both verdicts are identical by construction
 * rather than by duplicated code.
 *
 * It replays the same deterministic {@see PoolAwareLayout} the forward converter runs, pools of the bound graph
 * and pools the agent adds included ({@see PoolAwareLayout::placedPools}), and derives each frame's bounding box
 * from the same member rectangles ({@see PoolAwareLayout::memberRects}) with the same {@see FrameGeometry}
 * primitive, so the geometry it validates is exactly the geometry that will be persisted. It rejects the geometric
 * violations the membership validator cannot see:
 *   - a frame whose rectangle intersects the rectangle of a pool, restored or added by the agent: the editor keeps
 *     containers apart, so a frame around the pool, around actions of its lanes or around both is refused;
 *   - a non-member, non-frame, non-pool block whose centre falls inside a frame (visual capture of a foreign
 *     block; a pool is a background block, like a frame);
 *   - two frames whose rectangles intersect.
 *
 * Every error is anchored at blocks.&lt;frameIndex&gt; so the REST error mapper
 * ({@see \Bitrix\BizprocDesigner\Infrastructure\Rest\Service\GraphValidationErrorMapper})
 * recovers the offending frame's blockId. The check is a no-op for a graph without frames.
 */
final class FramePostLayoutChecker
{
	private readonly PoolAwareLayout $layout;
	private readonly ActivityRegistry $activityRegistry;

	public function __construct(
		?TopologyLayoutEngine $layoutEngine = null,
		?ActivityRegistry $activityRegistry = null,
		?NewPoolTemplate $newPoolTemplate = null,
	)
	{
		$this->activityRegistry = $activityRegistry ?? new ActivityRegistry();
		$this->layout = new PoolAwareLayout($layoutEngine, $this->activityRegistry, $newPoolTemplate);
	}

	/**
	 * @param array<string, PoolSnapshot> $pools snapshots of the bound graph keyed by the pool id
	 */
	public function check(
		AgentBlockCollection $blocks,
		AgentConnectionCollection $connections,
		string $path = 'blocks',
		array $pools = [],
	): Result
	{
		$result = new Result();

		$frames = $this->collectFrames($blocks);
		if ($frames === [])
		{
			return $result;
		}

		$positions = $this->layout->compute($blocks, $connections, $pools);
		$placedPools = $this->layout->placedPools($blocks, $positions, $pools);
		$blocksById = $this->indexById($blocks);

		foreach ($frames as $index => $frame)
		{
			$frames[$index]['rect'] = FrameGeometry::boundingBox(
				$this->layout->memberRects($frame['memberIds'], $positions, $blocksById, $placedPools),
			);
			$frames[$index]['memberSet'] = array_fill_keys($frame['memberIds'], true);
		}

		$backgroundIds = array_fill_keys(array_keys($placedPools), true);
		foreach ($frames as $frame)
		{
			$backgroundIds[$frame['id']] = true;
		}

		$this->addPoolOverlapErrors($result, $frames, $placedPools, $path);
		$this->addCaptureErrors($result, $frames, $backgroundIds, $blocks, $positions, $blocksById, $path);
		$this->addIntersectionErrors($result, $frames, $path);

		return $result;
	}

	/**
	 * A frame must not overlap a pool, restored or added by the agent. A frame of free blocks does not - the layout
	 * moves them clear of the restored pools and puts the new ones below everything - so the overlap comes from
	 * the pools or the actions of their lanes among the members. The agent does not see the lanes, so the refusal
	 * names those members: leaving them out clears the overlap, whichever pool it is with.
	 *
	 * @param list<array{index: int, id: string, memberIds: list<string>, rect: array{x: int, y: int, width: int, height: int}}> $frames
	 * @param array<string, PoolSnapshot> $pools {@see PoolAwareLayout::placedPools()}
	 */
	private function addPoolOverlapErrors(Result $result, array $frames, array $pools, string $path): void
	{
		$pinnedIds = $this->pinnedIds($pools);

		foreach ($frames as $frame)
		{
			$removedIds = array_values(array_unique(array_filter(
				$frame['memberIds'],
				static fn (mixed $memberId): bool => is_string($memberId) && isset($pinnedIds[$memberId]),
			)));
			$removal = $removedIds === []
				? ''
				: ': remove ' . implode(', ', array_map(static fn (string $id): string => "'{$id}'", $removedIds));

			foreach ($pools as $poolId => $pool)
			{
				if (FrameGeometry::rectsOverlap($frame['rect'], $pool->rect()))
				{
					$framePath = "{$path}.{$frame['index']}";
					$result->addError(GraphError::at(
						$framePath,
						"{$framePath}: frame '{$frame['id']}' overlaps pool '{$poolId}': a frame and a pool cannot"
							. ' overlap, so leave pools and the actions of their lanes out of memberBlockIds'
							. $removal,
						GraphErrorCode::FrameMembershipViolated,
					));
				}
			}
		}
	}

	/**
	 * Ids of the pools and of the actions of their lanes.
	 *
	 * @param array<string, PoolSnapshot> $pools {@see PoolAwareLayout::placedPools()}
	 * @return array<string, true>
	 */
	private function pinnedIds(array $pools): array
	{
		$pinnedIds = [];
		foreach ($pools as $poolId => $pool)
		{
			$pinnedIds[(string)$poolId] = true;
			foreach ($pool->laneMemberIds() as $memberId)
			{
				$pinnedIds[$memberId] = true;
			}
		}

		return $pinnedIds;
	}

	/**
	 * (a) A frame must not capture a foreign block: no non-member block's centre may lie inside it, except the
	 * background blocks - frames and pools, pinned or added by the agent.
	 *
	 * @param list<array{index: int, id: string, memberIds: list<string>, rect: array{x: int, y: int, width: int, height: int}, memberSet: array<string, true>}> $frames
	 * @param array<string, true> $backgroundIds
	 * @param array<string, array{x: int, y: int}> $positions
	 * @param array<string, AgentBlock> $blocksById
	 */
	private function addCaptureErrors(
		Result $result,
		array $frames,
		array $backgroundIds,
		AgentBlockCollection $blocks,
		array $positions,
		array $blocksById,
		string $path,
	): void
	{
		foreach ($frames as $frame)
		{
			foreach ($blocks as $block)
			{
				if (isset($backgroundIds[$block->id]) || isset($frame['memberSet'][$block->id]))
				{
					continue;
				}

				$position = $positions[$block->id] ?? null;
				if ($position === null)
				{
					continue;
				}

				$size = AgentBlockGeometry::hitTestSizeForType($block->type, $this->activityRegistry);
				if (FrameGeometry::contains(
					$frame['rect'],
					(int)$position['x'],
					(int)$position['y'],
					$size['width'],
					$size['height'],
				))
				{
					$framePath = "{$path}.{$frame['index']}";
					$result->addError(GraphError::at(
						$framePath,
						"{$framePath}: block '{$block->id}' is captured by frame '{$frame['id']}' but is not its member",
						GraphErrorCode::FrameMembershipViolated,
					));
				}
			}
		}
	}

	/**
	 * (b) Frames must not intersect: any two frame rectangles that overlap are rejected.
	 *
	 * @param list<array{index: int, id: string, rect: array{x: int, y: int, width: int, height: int}}> $frames
	 */
	private function addIntersectionErrors(Result $result, array $frames, string $path): void
	{
		$count = count($frames);
		for ($a = 0; $a < $count; $a++)
		{
			for ($b = $a + 1; $b < $count; $b++)
			{
				if (FrameGeometry::rectsOverlap($frames[$a]['rect'], $frames[$b]['rect']))
				{
					$framePath = "{$path}.{$frames[$a]['index']}";
					$result->addError(GraphError::at(
						$framePath,
						"{$framePath}: frames '{$frames[$a]['id']}' and '{$frames[$b]['id']}' intersect",
						GraphErrorCode::FramesIntersect,
					));
				}
			}
		}
	}

	/**
	 * Frames in the graph, in input order, so the index matches the request blocks.&lt;index&gt; position.
	 *
	 * @return list<array{index: int, id: string, memberIds: list<string>}>
	 */
	private function collectFrames(AgentBlockCollection $blocks): array
	{
		$frames = [];
		$index = 0;
		foreach ($blocks as $block)
		{
			if ($block instanceof AgentBlock && FrameBlockMatcher::matches($block->type, $block->presetId))
			{
				$frames[] = [
					'index' => $index,
					'id' => $block->id,
					'memberIds' => $block->memberBlockIds,
				];
			}

			$index++;
		}

		return $frames;
	}

	/**
	 * Indexes the agent blocks by their raw id, so members and captured blocks can be sized by type.
	 *
	 * @return array<string, AgentBlock>
	 */
	private function indexById(AgentBlockCollection $blocks): array
	{
		$index = [];
		foreach ($blocks as $block)
		{
			if ($block instanceof AgentBlock)
			{
				$index[$block->id] = $block;
			}
		}

		return $index;
	}
}
