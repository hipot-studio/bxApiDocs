<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity;

use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Validator\PoolBlockMatcher;

/**
 * A pool of the bound graph as it is saved, which an agent write carries over instead of building it from what
 * the agent sent. The node section is opaque to the server: of a lane it knows only the keys
 * {@see self::LANES_KEY} and {@see self::ACTIVITY_IDS_KEY}, and the single change it makes is striking out
 * of the lane membership the actions the agent no longer has.
 */
final class PoolSnapshot
{
	public const DEFAULT_WIDTH = 1008;
	public const DEFAULT_HEIGHT = 288;

	private const POOL_TYPE = 'pool';
	private const LANES_KEY = 'poolLanes';
	private const ACTIVITY_IDS_KEY = 'activityIds';

	/**
	 * @param array $block the saved Children[i].Node: id, type, position, dimensions, node, ports
	 * @param array $activity the saved child without its Node
	 * @param array<string, array{x: int, y: int}> $memberPositions saved positions of the lane members
	 */
	public function __construct(
		public readonly string $id,
		public readonly array $block,
		public readonly array $activity,
		public readonly array $memberPositions,
	) {}

	/**
	 * A pool the agent adds, shaped like a pool dropped from the editor palette: template size and lanes, no lane
	 * members. Once written it is a saved pool like any other, and a later write carries it over by its snapshot.
	 *
	 * @param array{x: int, y: int} $position
	 * @param array $nodeFields node fields besides the pool type and lanes (title, icon, colour)
	 * @param array $properties activity properties
	 */
	public static function forNewPool(
		string $id,
		array $position,
		NewPoolTemplate $template,
		array $nodeFields = [],
		array $properties = [],
	): self
	{
		$block = [
			'id' => $id,
			'type' => self::POOL_TYPE,
			'position' => $position,
			'dimensions' => [
				'width' => $template->width,
				'height' => $template->height,
			],
			'node' => $nodeFields + [
				'type' => self::POOL_TYPE,
				self::LANES_KEY => $template->lanes,
			],
			'ports' => [],
		];

		$activity = [
			'Name' => $id,
			'Type' => PoolBlockMatcher::POOL_CLASS,
			'Activated' => 'Y',
			'Properties' => $properties,
		];

		return new self($id, $block, $activity, []);
	}

	/**
	 * @return array{x: int, y: int, width: int, height: int}
	 */
	public function rect(): array
	{
		$position = is_array($this->block['position'] ?? null) ? $this->block['position'] : [];
		$dimensions = is_array($this->block['dimensions'] ?? null) ? $this->block['dimensions'] : [];

		return [
			'x' => (int)($position['x'] ?? 0),
			'y' => (int)($position['y'] ?? 0),
			'width' => self::readDimension($dimensions['width'] ?? null, self::DEFAULT_WIDTH),
			'height' => self::readDimension($dimensions['height'] ?? null, self::DEFAULT_HEIGHT),
		];
	}

	/**
	 * @return list<string>
	 */
	public function laneMemberIds(): array
	{
		$ids = [];
		foreach ($this->lanes() as $lane)
		{
			$activityIds = is_array($lane) ? ($lane[self::ACTIVITY_IDS_KEY] ?? null) : null;
			if (!is_array($activityIds))
			{
				continue;
			}

			foreach ($activityIds as $activityId)
			{
				if (is_string($activityId))
				{
					$ids[$activityId] = true;
				}
			}
		}

		return array_map('strval', array_keys($ids));
	}

	/**
	 * @param array<string, true> $presentIds
	 */
	public function withLanesPrunedTo(array $presentIds): self
	{
		$node = $this->node();
		if (!is_array($node[self::LANES_KEY] ?? null))
		{
			return $this;
		}

		$lanes = $node[self::LANES_KEY];

		foreach ($lanes as $index => $lane)
		{
			if (!is_array($lane) || !is_array($lane[self::ACTIVITY_IDS_KEY] ?? null))
			{
				continue;
			}

			$lanes[$index][self::ACTIVITY_IDS_KEY] = array_values(array_filter(
				$lane[self::ACTIVITY_IDS_KEY],
				static fn (mixed $activityId): bool => is_string($activityId) && isset($presentIds[$activityId]),
			));
		}

		$node[self::LANES_KEY] = $lanes;
		$block = $this->block;
		$block['node'] = $node;

		return new self($this->id, $block, $this->activity, $this->memberPositions);
	}

	/**
	 * The saved block in the shape {@see \Bitrix\BizprocDesigner\Internal\Entity\Block::createFromArray()} reads.
	 */
	public function toBlockArray(): array
	{
		$block = $this->block + ['activity' => $this->activity];
		$block['type'] = self::POOL_TYPE;
		$block['node'] = $this->node();
		$block['node']['type'] = self::POOL_TYPE;
		if (!is_array($block['ports'] ?? null))
		{
			$block['ports'] = [];
		}

		return $block;
	}

	private function node(): array
	{
		$node = $this->block['node'] ?? null;

		return is_array($node) ? $node : [];
	}

	private function lanes(): array
	{
		$lanes = $this->node()[self::LANES_KEY] ?? null;

		return is_array($lanes) ? $lanes : [];
	}

	private static function readDimension(mixed $value, int $default): int
	{
		return is_numeric($value) ? (int)$value : $default;
	}
}
