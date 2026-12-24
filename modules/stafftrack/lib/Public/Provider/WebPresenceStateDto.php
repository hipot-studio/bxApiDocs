<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider;

final class WebPresenceStateDto
{
	public function __construct(
		public readonly bool $available = false,
		public readonly bool $consent = false,
		public readonly int $postponedCount = 0,
		public readonly bool $postponementInForce = false,
		public readonly bool $postponementLimitReached = false,
		public readonly int $signalIntervalSec = WebPresenceStateProvider::SIGNAL_INTERVAL_SEC,
		public readonly int $minSignalGapSec = WebPresenceStateProvider::MIN_SIGNAL_GAP_SEC,
		public readonly int $zoneRadius = 0,
		public readonly bool $consentRevoked = false,
		public readonly ?int $consentGrantedAt = null,
		public readonly int $serverNow = 0,
		/** @see AutoStartStateProvider::getState() null where the start of the day from the office does not work */
		public readonly ?array $autoStart = null,
	)
	{
	}

	/**
	 * @return array{
	 *     available: bool,
	 *     consent: bool,
	 *     postponedCount: int,
	 *     postponementInForce: bool,
	 *     postponementLimitReached: bool,
	 *     signalIntervalSec: int,
	 *     minSignalGapSec: int,
	 *     zoneRadius: int,
	 *     consentRevoked: bool,
	 *     consentGrantedAt: ?int,
	 *     serverNow: int,
	 *     autoStart?: array<string, mixed>,
	 * }
	 */
	public function toArray(): array
	{
		$state = [
			'available' => $this->available,
			'consent' => $this->consent,
			'postponedCount' => $this->postponedCount,
			'postponementInForce' => $this->postponementInForce,
			'postponementLimitReached' => $this->postponementLimitReached,
			'signalIntervalSec' => $this->signalIntervalSec,
			'minSignalGapSec' => $this->minSignalGapSec,
			'zoneRadius' => $this->zoneRadius,
			'consentRevoked' => $this->consentRevoked,
			'consentGrantedAt' => $this->consentGrantedAt,
			'serverNow' => $this->serverNow,
		];

		// the client takes a missing block for none, the way a portal before the feature answers
		if ($this->autoStart !== null)
		{
			$state['autoStart'] = $this->autoStart;
		}

		return $state;
	}
}
