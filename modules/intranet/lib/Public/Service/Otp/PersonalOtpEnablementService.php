<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Service\Otp;

use Bitrix\Intranet\Internal\Integration\Bitrix24\CreatorEmailConfirmationService;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

class PersonalOtpEnablementService
{
	public const ERROR_NOT_CONFIRMED = 'INTRANET_OTP_CREATOR_EMAIL_NOT_CONFIRMED';
	public const ERROR_CHECK_FAILED = 'INTRANET_OTP_CREATOR_EMAIL_CHECK_FAILED';

	public function __construct(
		private readonly CreatorEmailConfirmationService $confirmationService = new CreatorEmailConfirmationService(),
	)
	{
	}

	/**
	 * Checks the product restriction on personal OTP enablement after the caller has checked access.
	 *
	 * @param int $actorUserId Trusted identity of the user initiating enablement.
	 * @param int $targetUserId Target resolved by the caller's access checks.
	 * @return Result
	 */
	public function check(int $actorUserId, int $targetUserId): Result
	{
		$result = new Result();

		if ($actorUserId <= 0 || $targetUserId <= 0)
		{
			return $result->addError($this->createError(self::ERROR_CHECK_FAILED));
		}

		if ($actorUserId !== $targetUserId || !$this->confirmationService->isCloud())
		{
			return $result;
		}

		$creatorId = $this->confirmationService->getCreatorId();
		if ($creatorId <= 0)
		{
			return $result->addError($this->createError(self::ERROR_CHECK_FAILED));
		}

		if ($targetUserId === $creatorId && !$this->confirmationService->isConfirmed())
		{
			$result->addError($this->createError(self::ERROR_NOT_CONFIRMED));
		}

		return $result;
	}

	private function createError(string $code): Error
	{
		return new Error(Loc::getMessage($code) ?? $code, $code);
	}
}
