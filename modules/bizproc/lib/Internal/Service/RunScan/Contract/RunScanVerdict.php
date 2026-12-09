<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\Contract;

/**
 * What a source decided about a candidate.
 */
final class RunScanVerdict
{
	private const FIRE = 'fire';
	private const SKIP = 'skip';
	private const DEFER = 'defer';
	private const EXHAUSTED = 'exhausted';

	private function __construct(
		private readonly string $kind,
		public readonly array $payload = [],
		public readonly ?\CBPActivity $loadedRoot = null,
	)
	{
	}

	/**
	 * The candidate fires: $payload is what the handler receives.
	 *
	 * @param \CBPActivity|null $loadedRoot the root of the run the check has unpacked, so the marker of the base
	 * is read from it with no second unpacking
	 */
	public static function fire(array $payload, ?\CBPActivity $loadedRoot = null): self
	{
		return new self(self::FIRE, $payload, $loadedRoot);
	}

	/** Not a candidate at the moment of the check: nothing is marked. */
	public static function skip(): self
	{
		return new self(self::SKIP);
	}

	/** The run waits legally: the pair of the run and the subscription is checked again later. */
	public static function defer(): self
	{
		return new self(self::DEFER);
	}

	/** The budget of the pass ran out before the candidate was decided: it stays a candidate of a later pass. */
	public static function exhausted(): self
	{
		return new self(self::EXHAUSTED);
	}

	public function isFire(): bool
	{
		return $this->kind === self::FIRE;
	}

	public function isDefer(): bool
	{
		return $this->kind === self::DEFER;
	}

	public function isExhausted(): bool
	{
		return $this->kind === self::EXHAUSTED;
	}
}
