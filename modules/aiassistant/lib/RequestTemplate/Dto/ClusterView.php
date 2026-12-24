<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Dto;

/**
 * A section of the catalog named by the system set: a heading, a place in the order and the keys of
 * the records it holds.
 *
 * The keys and not the records themselves: every record of the answer lives once in the `items`
 * map, and a cluster, a section and a search result all point into it.
 */
final class ClusterView
{
	/** @param string[] $itemIds */
	public function __construct(
		public readonly string $code,
		public readonly string $title,
		public readonly int $sort,
		public readonly array $itemIds,
	)
	{
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'code' => $this->code,
			'title' => $this->title,
			'sort' => $this->sort,
			'items' => array_values($this->itemIds),
		];
	}
}
