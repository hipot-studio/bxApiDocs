<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider\RunDiagnostics\Dto;

/**
 * The outcome of the run of a debug session by the nodes of the scheme, read at {@see self::$readAt}: the journal of
 * the run overlaid with what the live process does at that moment, and the row of the trace of the session each node
 * leads to. A node without diagnostic data is absent.
 */
final class RunDiagnostics
{
	/**
	 * @param bool $isLive the process of the run is alive: its nodes may change
	 * @param array<string, array{
	 *     state: string,
	 *     attempts: int,
	 *     errorAttempts: int,
	 *     stopPoint: bool,
	 *     reason: ?string,
	 *     waitKind: ?string,
	 *     entry: array{id: int, modified: ?int, type: int, title: string, note: string}|null,
	 *     tasks: list<array{id: int, name: string}>,
	 *     traceId: ?int,
	 * }> $nodes node name => outcome; `tasks` - the tasks of a node waiting for the answer the user of the request
	 *     is to give
	 */
	public function __construct(
		public readonly int $sessionId,
		public readonly string $workflowId,
		public readonly int $readAt,
		public readonly bool $isLive,
		public readonly array $nodes,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'sessionId' => $this->sessionId,
			'workflowId' => $this->workflowId,
			'readAt' => $this->readAt,
			'isLive' => $this->isLive,
			'nodes' => $this->nodes,
		];
	}
}
