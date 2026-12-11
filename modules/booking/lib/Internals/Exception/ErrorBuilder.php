<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Exception;

use Bitrix\Main\Error;

class ErrorBuilder
{
	/**
	 * Data reaches the client only when the exception is public: the same error travels to a public form.
	 * `isPublic` is written after the data, so data of its own cannot replace it.
	 */
	public static function buildFromException(Exception $exception): Error
	{
		$publicCode = $exception->getPublicCode();
		$customData = $exception->isPublic() ? $exception->getCustomData() : [];

		return new Error(
			$exception->getMessage(),
			$publicCode === '' ? $exception->getCode() : $publicCode,
			[
				...$customData,
				'isPublic' => $exception->isPublic(),
			]
		);
	}

	public static function build(string $message, int|string $code = 0, bool $isPublic = false): Error
	{
		return new Error(
			$message,
			$code,
			[
				'isPublic' => $isPublic,
			]
		);
	}
}
