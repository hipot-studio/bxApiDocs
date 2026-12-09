<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan;

/**
 * The state of a subscription inside the pass of its source: the quota left, the firings of the pass and the burst
 * decided to fire beyond the quota, the pairs a delivery refused in this pass, and whether it had its turn - a
 * candidate of it was decided.
 */
final class RunScanPassTurn
{
	/** Nothing more of the subscription is handled in this pass. */
	public bool $isDone = false;

	/** A candidate of the subscription was decided in the pass: its round of the deliveries comes later next time. */
	public bool $isServed = false;

	/** Firings of the subscription started in the pass. */
	public int $fired = 0;

	/**
	 * @var list<RunScanKeptFiring> the candidates decided to fire past the quota or the limit, delivered after the
	 * reads of the pass while its budget lasts
	 */
	public array $burst = [];

	/** @var array<int, true> */
	private array $deniedSources = [];

	public function __construct(
		public readonly RunScanPassSubscription $item,
		public int $quotaLeft,
	)
	{
	}

	public function getId(): int
	{
		return $this->item->getId();
	}

	public function getThresholdSeconds(): int
	{
		return $this->item->subscription->conditions->thresholdSeconds;
	}

	public function canFire(): bool
	{
		return !$this->isDone && $this->quotaLeft >= 1;
	}

	public function denySource(int $sourceTemplateId): void
	{
		$this->deniedSources[$sourceTemplateId] = true;
	}

	public function isSourceAllowed(int $sourceTemplateId): bool
	{
		return !isset($this->deniedSources[$sourceTemplateId]);
	}
}
