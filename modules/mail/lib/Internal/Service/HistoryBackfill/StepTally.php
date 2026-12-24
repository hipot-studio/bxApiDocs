<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\HistoryBackfill;

/**
 * What one step of the projection pass has spent so far: rows of the projection, messages accounted for,
 * failures and whether an indivisible component went above the limits.
 */
final class StepTally
{
	public int $rows = 0;
	public int $read = 0;
	public int $failed = 0;
	public int $components = 0;
	public bool $oversized = false;

	/**
	 * Counts one projected component.
	 *
	 * @param array{rows: int, messageIds: int[], oversized: bool, failed: bool} $result
	 */
	public function add(array $result): void
	{
		$this->rows += (int)$result['rows'];
		$this->read += count($result['messageIds']);
		$this->failed += $result['failed'] ? 1 : 0;
		$this->oversized = $this->oversized || (bool)$result['oversized'];
		$this->components++;
	}

	/** Counts a letter whose projection was found settled without projecting it: read, nothing written. */
	public function addSettled(): void
	{
		$this->read++;
		$this->components++;
	}

	public function isSpent(int $rowLimit, int $readLimit): bool
	{
		return $this->rows >= $rowLimit || $this->read >= $readLimit;
	}
}
