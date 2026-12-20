<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\Otp;

use Bitrix\Intranet\Internal\Enum\Otp\SmsSendOutcome;

final class SmsSendState
{
	public function __construct(
		public readonly SmsSendOutcome $outcome,
		public readonly ?int $resendAt,
	)
	{
	}

	/**
	 * @return array{outcome: string, resendAt: int|null}
	 */
	public function toArray(): array
	{
		return [
			'outcome' => $this->outcome->value,
			'resendAt' => $this->resendAt,
		];
	}
}
