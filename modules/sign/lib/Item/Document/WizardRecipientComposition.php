<?php

namespace Bitrix\Sign\Item\Document;

use Bitrix\Sign\Contract;

final class WizardRecipientComposition implements Contract\Item
{
	/** @var list<int> */
	public readonly array $signerIds;

	/** @var list<int> */
	public readonly array $handOutIds;

	/** @var list<int> */
	public readonly array $excludedIds;

	/** @var list<array{entityType: string, entityId: int|string, total: int, effective: int, overlap: int}> */
	private readonly array $chips;

	/** @var array{total: int, effective: int}|null */
	private readonly ?array $excludedChip;

	private readonly int $overlapCount;

	/** @var list<int>|null */
	private readonly ?array $overlapIds;

	/**
	 * Stores the resolved server-side composition and its safe preview aggregates.
	 *
	 * @param list<int> $signerIds
	 * @param list<int> $handOutIds
	 * @param list<int> $excludedIds
	 * @param list<array{entityType: string, entityId: int|string, total: int, effective: int, overlap: int}> $chips
	 * @param array{total: int, effective: int}|null $excludedChip
	 * @param list<int>|null $overlapIds
	 */
	public function __construct(
		array $signerIds,
		array $handOutIds,
		array $excludedIds,
		array $chips,
		?array $excludedChip,
		int $overlapCount,
		?array $overlapIds = null,
	)
	{
		$this->signerIds = self::normalizeIds($signerIds);
		$this->handOutIds = self::normalizeIds($handOutIds);
		$this->excludedIds = self::normalizeIds($excludedIds);
		$this->chips = array_values($chips);
		$this->excludedChip = $excludedChip;
		$this->overlapCount = max(0, $overlapCount);
		$this->overlapIds = $overlapIds === null ? null : self::normalizeIds($overlapIds);
	}

	/**
	 * Returns the resolved server-side overlap, or null for legacy compositions.
	 *
	 * @return list<int>|null
	 */
	public function getOverlapIds(): ?array
	{
		return $this->overlapIds;
	}

	/**
	 * Returns aggregates that are safe to expose without resolved employee identifiers.
	 *
	 * @return array{
	 *     signerCount: int,
	 *     handOutCount: int,
	 *     excludedCount: int,
	 *     overlapCount: int,
	 *     chips: list<array{
	 *         entityType: string,
	 *         entityId: int|string,
	 *         total: int,
	 *         effective: int,
	 *         overlap: int,
	 *     }>,
	 *     excludedChip: array{total: int, effective: int}|null,
	 * }
	 */
	public function toPreviewArray(): array
	{
		return [
			'signerCount' => count($this->signerIds),
			'handOutCount' => count($this->handOutIds),
			'excludedCount' => count($this->excludedIds),
			'overlapCount' => $this->overlapCount,
			'chips' => $this->chips,
			'excludedChip' => $this->excludedChip,
		];
	}

	/**
	 * @param array<int|string> $ids
	 *
	 * @return list<int>
	 */
	private static function normalizeIds(array $ids): array
	{
		$normalized = [];
		foreach ($ids as $id)
		{
			$id = (int)$id;
			if ($id > 0)
			{
				$normalized[$id] = true;
			}
		}

		$ids = array_keys($normalized);
		sort($ids, SORT_NUMERIC);

		return $ids;
	}
}
