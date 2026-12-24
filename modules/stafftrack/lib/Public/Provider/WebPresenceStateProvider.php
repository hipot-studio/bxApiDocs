<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\StaffTrack\Dictionary\Option;
use Bitrix\StaffTrack\Internal\Service\Office\PresenceService;
use Bitrix\StaffTrack\Provider\OptionProvider;

class WebPresenceStateProvider
{
	public const POSTPONEMENT_LIMIT = 3;
	public const POSTPONEMENT_HOLD_SEC = 86400;
	public const SIGNAL_INTERVAL_SEC = 1800;
	public const MIN_SIGNAL_GAP_SEC = 300;

	private const CONSENT_GIVEN = 'Y';
	private const CONSENT_REVOKED = 'N';

	private PresenceService $presenceService;
	private OptionProvider $optionProvider;

	public function __construct(
		?PresenceService $presenceService = null,
		?OptionProvider $optionProvider = null,
		private ?AutoStartStateProvider $autoStartStateProvider = null,
	)
	{
		$this->presenceService = $presenceService ?? new PresenceService();
		$this->optionProvider = $optionProvider ?? OptionProvider::getInstance();
	}

	public function getState(int $userId, ?int $now = null): WebPresenceStateDto
	{
		$serverNow = $now ?? time();

		if ($userId <= 0 || !$this->presenceService->isWebSignalAllowed($userId))
		{
			return new WebPresenceStateDto(serverNow: $serverNow);
		}

		$options = $this->optionProvider->getUserOptions($userId);
		$value = static fn (Option $option): string => (string)(($options[$option->value] ?? null)?->getValue() ?? '');

		$postponedCount = max(0, (int)$value(Option::WEB_PRESENCE_POSTPONED_COUNT));
		$postponedAt = (int)$value(Option::WEB_PRESENCE_POSTPONED_AT);
		$consent = $value(Option::WEB_PRESENCE_CONSENT);
		$consentAt = (int)$value(Option::WEB_PRESENCE_CONSENT_AT);

		return new WebPresenceStateDto(
			available: true,
			consent: $consent === self::CONSENT_GIVEN,
			postponedCount: $postponedCount,
			postponementInForce: $postponedAt > 0 && $serverNow - $postponedAt < self::POSTPONEMENT_HOLD_SEC,
			postponementLimitReached: $postponedCount >= self::POSTPONEMENT_LIMIT,
			zoneRadius: max(0, (int)($this->presenceService->getOfficeZone($userId)['geoRadius'] ?? 0)),
			consentRevoked: $consent === self::CONSENT_REVOKED,
			consentGrantedAt: $consentAt > 0 ? $consentAt : null,
			serverNow: $serverNow,
			autoStart: $this->getAutoStartStateProvider()->getState($userId, $serverNow),
		);
	}

	private function getAutoStartStateProvider(): AutoStartStateProvider
	{
		return $this->autoStartStateProvider ??= new AutoStartStateProvider(optionProvider: $this->optionProvider);
	}
}
