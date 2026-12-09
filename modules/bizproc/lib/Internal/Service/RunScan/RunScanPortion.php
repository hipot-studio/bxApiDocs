<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan;

use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanCandidate;

/**
 * The candidates of a read decided at once ({@see RunScanCandidateDecider}) and where they are in the read: the place
 * of the first of them and the position before it, so a candidate kept for the burst knows where its read goes on
 * from if it is not delivered.
 */
final class RunScanPortion
{
	/**
	 * @param list<RunScanCandidate> $candidates
	 * @param int $offset the place of the first candidate in the read
	 * @param RunScanCandidate|null $before the position before the first candidate
	 * @param RunScanReadTrail|null $trail the reads of the position the read belongs to
	 * @param int $read the number of the read in the trail
	 */
	public function __construct(
		public readonly array $candidates,
		public readonly int $offset,
		public readonly ?RunScanCandidate $before,
		public readonly ?RunScanReadTrail $trail,
		public readonly int $read,
	)
	{
	}

	/**
	 * @param \Closure $splitIntoPortions (list<RunScanCandidate>, int): list<list<RunScanCandidate>>
	 * @return array{self, self|null} the first half by runs and the rest
	 */
	public function split(int $runs, \Closure $splitIntoPortions): array
	{
		$parts = $splitIntoPortions($this->candidates, $runs);
		$first = $parts[0] ?? [];
		$rest = array_merge(...array_slice($parts, 1));
		$firstPortion = new self($first, $this->offset, $this->before, $this->trail, $this->read);
		if ($rest === [])
		{
			return [$firstPortion, null];
		}

		return [
			$firstPortion,
			new self(
				$rest,
				$this->offset + count($first),
				RunScanCandidateDecider::positionOf($first[count($first) - 1]),
				$this->trail,
				$this->read,
			),
		];
	}
}
