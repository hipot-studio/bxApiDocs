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

class RevokeWebPresenceConsent
{
	private const CONSENT_REVOKED = 'N';

	private OptionService $optionService;
	private OptionProvider $optionProvider;
	private PresenceService $presenceService;

	public function __construct(
		private readonly int $userId,
		?OptionService $optionService = null,
		?OptionProvider $optionProvider = null,
		?PresenceService $presenceService = null,
	)
	{
		$this->optionService = $optionService ?? OptionService::getInstance();
		$this->optionProvider = $optionProvider ?? OptionProvider::getInstance();
		$this->presenceService = $presenceService ?? new PresenceService();
	}

	public function execute(): Result
	{
		$result = new Result();

		if ($this->userId <= 0 || !$this->presenceService->isWebPresenceEnabled())
		{
			return $result->addError(
				new Error('Web presence is unavailable', OfficePresenceErrorCode::WEB_UNAVAILABLE),
			);
		}

		$this->optionService->save($this->userId, Option::WEB_PRESENCE_CONSENT, self::CONSENT_REVOKED);

		$this->optionProvider->invalidateCache($this->userId);

		return $result;
	}
}
