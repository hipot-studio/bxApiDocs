<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan;

use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanCandidate;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanVerdict;

/**
 * A candidate decided to fire past the quota or the limit, kept for the burst of the pass with its payload, and where
 * it was read: one not delivered stops the position of its read before it ({@see RunScanReadTrail}).
 */
final class RunScanKeptFiring
{
	public function __construct(
		public readonly RunScanCandidate $candidate,
		public readonly RunScanVerdict $verdict,
		public readonly ?RunScanReadTrail $trail,
		public readonly int $read,
		public readonly int $index,
		public readonly ?RunScanCandidate $before,
	)
	{
	}

	/** The firing is not delivered in the pass: its read goes on from before it. */
	public function giveUp(): void
	{
		$this->trail?->addUndelivered($this->read, $this->index, $this->before);
	}
}
