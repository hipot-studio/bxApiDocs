<?php

declare(strict_types=1);

namespace Bitrix\Landing\Markup;

/**
 * Successive writes of one person in the retouch editor make one step of the landing history while
 * the pauses between them are short. The top step of the history is extended by the next write only
 * when its series mark is open, it was written by the same person for the same block, its version is
 * still the current version of the block and the last write of the series was at most PAUSE_SECONDS ago.
 */
final class RetouchSeries
{
	public const PAUSE_SECONDS = 60;

	private int $userId;
	private ?\Closure $now;

	/**
	 * @param int $userId The person who writes.
	 * @param \Closure|null $now fn(): int - the clock in unix seconds, time() by default.
	 */
	public function __construct(int $userId, ?\Closure $now = null)
	{
		$this->userId = $userId;
		$this->now = $now;
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function now(): int
	{
		return $this->now ? (int)($this->now)() : time();
	}

	/**
	 * Whether the next write extends the step with the given params instead of making a new one.
	 * @param array $params Params of the top step of the history.
	 * @param int $authorId Author of the top step.
	 * @param int $blockId Block the write goes to.
	 * @param string $currentManifestJson Manifest column of the block before the write.
	 * @return bool
	 */
	public function canExtend(array $params, int $authorId, int $blockId, string $currentManifestJson): bool
	{
		$series = $params['retouchSeries'] ?? null;
		if (
			!is_array($series)
			|| ($series['closed'] ?? null) !== false
			|| !is_int($series['writtenAt'] ?? null)
		)
		{
			return false;
		}

		// a write without a known person extends nothing: steps of such writes are recorded under a stand-in
		if (
			$this->userId <= 0
			|| $authorId !== $this->userId
			|| ($params['block'] ?? null) !== $blockId
			|| ($params['manifestAfter'] ?? null) !== $currentManifestJson
		)
		{
			return false;
		}

		$pause = $this->now() - $series['writtenAt'];

		return $pause >= 0 && $pause <= self::PAUSE_SECONDS;
	}
}
