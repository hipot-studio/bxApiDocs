<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunDiagnostics;

final class JournalProjectionResult
{
	/**
	 * @param array<string, NodeOutcome> $nodes node name => outcome, only nodes with journal records
	 * @param int $unmatchedCount records whose activity is not in the template
	 * @param string|null $lastErrorNode node of the last error among nodes that ended with an error
	 * @param bool $isEndedOnLastError no node moved the run on after the last error: the run ended on it
	 */
	public function __construct(
		public readonly array $nodes,
		public readonly int $unmatchedCount,
		public readonly ?string $lastErrorNode,
		public readonly bool $isEndedOnLastError = false,
	)
	{
	}
}
