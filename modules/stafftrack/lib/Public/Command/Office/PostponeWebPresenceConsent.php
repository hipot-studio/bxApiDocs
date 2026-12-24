<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Office;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Dictionary\OfficePresenceErrorCode;
use Bitrix\StaffTrack\Dictionary\Option;
use Bitrix\StaffTrack\Provider\OptionProvider;
use Bitrix\StaffTrack\Public\Provider\WebPresenceStateProvider;
use Bitrix\StaffTrack\Service\OptionService;

class PostponeWebPresenceConsent
{
	private WebPresenceStateProvider $stateProvider;
	private OptionService $optionService;
	private OptionProvider $optionProvider;

	public function __construct(
		private readonly int $userId,
		?WebPresenceStateProvider $stateProvider = null,
		?OptionService $optionService = null,
		?OptionProvider $optionProvider = null,
	)
	{
		$this->optionProvider = $optionProvider ?? OptionProvider::getInstance();
		$this->stateProvider = $stateProvider ?? new WebPresenceStateProvider(optionProvider: $this->optionProvider);
		$this->optionService = $optionService ?? OptionService::getInstance();
	}

	public function execute(?int $now = null): Result
	{
		$result = new Result();
		$serverNow = $now ?? time();

		$state = $this->stateProvider->getState($this->userId, $serverNow);

		if (!$state->available || $state->postponementLimitReached)
		{
			return $result->addError(
				new Error('Web presence is unavailable', OfficePresenceErrorCode::WEB_UNAVAILABLE),
			);
		}

		if ($state->postponementInForce)
		{
			return $result;
		}

		if ($this->countPostponement($state->postponedCount))
		{
			$this->optionService->save($this->userId, Option::WEB_PRESENCE_POSTPONED_AT, (string)$serverNow);
		}

		$this->optionProvider->invalidateCache($this->userId);

		return $result;
	}

	private function countPostponement(int $postponedCount): bool
	{
		$stored = $this->optionProvider->getOption($this->userId, Option::WEB_PRESENCE_POSTPONED_COUNT)?->getValue();
		$next = (string)($postponedCount + 1);

		if ($stored === null)
		{
			return $this->optionService->insertIfAbsent($this->userId, Option::WEB_PRESENCE_POSTPONED_COUNT, $next);
		}

		return $this->optionService->replaceIfEquals(
			$this->userId,
			Option::WEB_PRESENCE_POSTPONED_COUNT,
			(string)$stored,
			$next,
		);
	}
}
