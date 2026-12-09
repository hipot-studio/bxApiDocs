<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TestRun\Dto;

/**
 * Plan of a test run the author confirms before the start: what the run will skip, run on test data,
 * take pinned and execute for real. It is the plan and not the list of the nodes the run has reached.
 *
 * Each item is `{activityPath, activityRef: {blockId}, title, targets, reason, reasonCode?, portId?}`, where
 * `targets` are the ids of the targets declared by the activity and never their values, `reasonCode` is
 * a code of {@see \Bitrix\Bizproc\Internal\Service\TestRun\DecisionReason} and `portId` is the route a pinned
 * node leaves by. A summary stored before the codes has neither key.
 */
final class RunSummary
{
	public function __construct(
		public readonly array $skipped = [],
		public readonly array $withTestData = [],
		public readonly array $pinned = [],
		public readonly array $executed = [],
	)
	{
	}

	public function toArray(): array
	{
		return [
			'skipped' => $this->skipped,
			'withTestData' => $this->withTestData,
			'pinned' => $this->pinned,
			'executed' => $this->executed,
		];
	}

	public static function fromArray(array $data): self
	{
		return new self(
			self::itemsOf($data['skipped'] ?? null),
			self::itemsOf($data['withTestData'] ?? null),
			self::itemsOf($data['pinned'] ?? null),
			self::itemsOf($data['executed'] ?? null),
		);
	}

	private static function itemsOf(mixed $items): array
	{
		return is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
	}
}
