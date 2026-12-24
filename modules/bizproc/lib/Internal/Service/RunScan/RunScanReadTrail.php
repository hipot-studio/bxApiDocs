<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan;

use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanCandidate;

/**
 * The reads of one position of a pass - the windows from the cursor, the band of a threshold, a catch-up - in their
 * order: a candidate is told by the read and its place in it. A candidate decided to fire and kept for the burst but
 * not delivered ends what the reads decided, so the position stops before it and the next pass goes on from there.
 */
final class RunScanReadTrail
{
	private int $read = 0;

	/** @var array{int, int}|null the read and the place the decided prefix of the reads ended at */
	private ?array $stop = null;

	/** @var array{read: int, index: int, before: ?RunScanCandidate}|null the first candidate not delivered */
	private ?array $undelivered = null;

	/** Starts the next read: the number of it. */
	public function begin(): int
	{
		return ++$this->read;
	}

	/** The number of the read going on: 0 - none yet. */
	public function getRead(): int
	{
		return $this->read;
	}

	/** The decided prefix of the reads ends before the candidate at this place. */
	public function stopAt(int $read, int $index): void
	{
		$this->stop ??= [$read, $index];
	}

	/**
	 * The decided prefix of the reads goes on past where it stopped: the subscriptions that held it lag behind, and the
	 * rest of the read is decided for the others.
	 */
	public function goOn(): void
	{
		$this->stop = null;
	}

	/**
	 * Whether the reading goes on from before the candidate at this place ({@see self::getRestart()}).
	 */
	public function restartsBefore(int $read, int $index): bool
	{
		return
			$this->getRestart() !== null
			&& self::precedes($this->undelivered['read'], $this->undelivered['index'], $read, $index)
		;
	}

	/**
	 * @param RunScanCandidate|null $before the position before the candidate: the one before it in the read, or the
	 * position the read started after
	 */
	public function addUndelivered(int $read, int $index, ?RunScanCandidate $before): void
	{
		if ($this->undelivered === null || self::precedes($read, $index, ...$this->toPlace($this->undelivered)))
		{
			$this->undelivered = ['read' => $read, 'index' => $index, 'before' => $before];
		}
	}

	/**
	 * @return array{before: ?RunScanCandidate}|null the position the reading goes on after, a candidate not delivered
	 * within the decided prefix stopping it; null - the position the reads came to stays
	 */
	public function getRestart(): ?array
	{
		$undelivered = $this->undelivered;
		if ($undelivered === null)
		{
			return null;
		}
		if ($this->stop !== null && !self::precedes($undelivered['read'], $undelivered['index'], ...$this->stop))
		{
			return null;
		}

		return ['before' => $undelivered['before']];
	}

	/**
	 * @return array{int, int}
	 */
	private function toPlace(array $undelivered): array
	{
		return [$undelivered['read'], $undelivered['index']];
	}

	private static function precedes(int $read, int $index, int $otherRead, int $otherIndex): bool
	{
		return $read < $otherRead || ($read === $otherRead && $index < $otherIndex);
	}
}
