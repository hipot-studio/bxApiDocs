<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\Otp;

use Bitrix\Main\Error;

final class SmsSendResult
{
	private const TIMEOUT_ERROR_CODE = 'SMS_TIMEOUT';

	public function __construct(
		public readonly bool $isSent,
		public readonly bool $isTimeout,
		public readonly ?int $resendAt,
	)
	{
	}

	/**
	 * @param mixed $response Answer of the SMS sending action.
	 * @param Error[] $errors Errors the action has ended with.
	 */
	public static function fromResponse(mixed $response, array $errors): self
	{
		$response = is_array($response) ? $response : [];
		$timeLeft = $response['timeLeft'] ?? null;
		$resendAt = $response['smsResendAt'] ?? null;

		return new self(
			$errors === [] && is_int($timeLeft) && $timeLeft >= 0,
			self::isTimeout($errors),
			is_int($resendAt) && $resendAt >= 0 ? $resendAt : null,
		);
	}

	/**
	 * @param Error[] $errors
	 */
	private static function isTimeout(array $errors): bool
	{
		foreach ($errors as $error)
		{
			if ($error->getCode() !== self::TIMEOUT_ERROR_CODE)
			{
				return false;
			}
		}

		return $errors !== [];
	}
}
