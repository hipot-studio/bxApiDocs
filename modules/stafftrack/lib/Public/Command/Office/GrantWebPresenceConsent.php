<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Office;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Dictionary\OfficePresenceErrorCode;
use Bitrix\StaffTrack\Dictionary\Option;
use Bitrix\StaffTrack\Internal\Service\Office\PresenceService;
use Bitrix\StaffTrack\Provider\OptionProvider;
use Bitrix\StaffTrack\Service\OptionService;

class GrantWebPresenceConsent
{
	private const CONSENT_GIVEN = 'Y';

	private PresenceService $presenceService;
	private OptionService $optionService;
	private OptionProvider $optionProvider;

	public function __construct(
		private readonly int $userId,
		?PresenceService $presenceService = null,
		?OptionService $optionService = null,
		?OptionProvider $optionProvider = null,
	)
	{
		$this->presenceService = $presenceService ?? new PresenceService();
		$this->optionService = $optionService ?? OptionService::getInstance();
		$this->optionProvider = $optionProvider ?? OptionProvider::getInstance();
	}

	public function execute(?int $now = null): Result
	{
		$result = new Result();

		if ($this->userId <= 0 || !$this->presenceService->isWebSignalAllowed($this->userId))
		{
			return $result->addError(
				new Error('Web presence is unavailable', OfficePresenceErrorCode::WEB_UNAVAILABLE),
			);
		}

		$consent = $this->optionProvider->getOption($this->userId, Option::WEB_PRESENCE_CONSENT)?->getValue();
		if ($consent === self::CONSENT_GIVEN)
		{
			return $result;
		}

		$this->optionService->save($this->userId, Option::WEB_PRESENCE_CONSENT, self::CONSENT_GIVEN);
		$this->optionService->save($this->userId, Option::WEB_PRESENCE_CONSENT_AT, (string)($now ?? time()));

		$this->optionProvider->invalidateCache($this->userId);

		return $result;
	}
}
