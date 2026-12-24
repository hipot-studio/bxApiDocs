<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

final class OpenSignal
{
	private function __construct(
		public readonly ?OpenReason $hostReason = null,
		public readonly ?int $httpStatus = null,
		public readonly ?string $platformCode = null,
		public readonly ?int $retryAfterSec = null,
		public readonly ?string $platformReason = null,
		public readonly bool $responseVerified = false,
	)
	{
	}

	public static function platform(
		int $httpStatus,
		?string $platformCode,
		bool $verified,
		?int $retryAfterSec,
		?string $platformReason = null,
	): self
	{
		return new self(
			httpStatus: $httpStatus,
			platformCode: $verified ? $platformCode : null,
			retryAfterSec: $verified ? $retryAfterSec : null,
			platformReason: $verified ? $platformReason : null,
			responseVerified: $verified,
		);
	}

	public static function host(OpenReason $reason): self
	{
		return new self(hostReason: $reason);
	}

	public static function transportUnknown(): self
	{
		return self::host(OpenReason::ResponseLost);
	}

	public static function notSent(): self
	{
		return self::host(OpenReason::LockTimeout);
	}
}
