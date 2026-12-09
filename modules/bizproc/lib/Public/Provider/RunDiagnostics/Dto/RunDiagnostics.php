<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider\RunDiagnostics\Dto;

/**
 * The outcome of one production run by the nodes of the scheme, read at {@see self::$readAt}: the journal of the run
 * overlaid with what the live process does at that moment. A node without diagnostic data is absent.
 */
final class RunDiagnostics
{
	/**
	 * @param array<string, array{
	 *     state: string,
	 *     attempts: int,
	 *     errorAttempts: int,
	 *     stopPoint: bool,
	 *     reason: ?string,
	 *     waitKind: ?string,
	 *     entry: array{id: int, modified: ?int, type: int, title: string, note: string}|null,
	 * }> $nodes node name => outcome
	 * @param array{
	 *     empty: bool,
	 *     truncated: bool,
	 *     capped: bool,
	 *     restricted: bool,
	 *     activeTill: ?int,
	 *     canEnable: bool,
	 * } $journal
	 */
	public function __construct(
		public readonly RunItem $run,
		public readonly int $readAt,
		public readonly array $nodes,
		public readonly int $unmatchedCount,
		public readonly array $journal,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'run' => $this->run->toArray(),
			'readAt' => $this->readAt,
			'nodes' => $this->nodes,
			'unmatchedCount' => $this->unmatchedCount,
			'journal' => $this->journal,
		];
	}
}
