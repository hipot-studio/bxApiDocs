<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\Otp;

/**
 * What a remembered SMS send belongs to: the login attempt, its user and the phone the code went to.
 */
final class SmsSendBinding
{
	public function __construct(
		public readonly int $userId,
		public readonly string $attemptId,
		public readonly string $phoneHash,
	)
	{
	}

	public function equals(self $binding): bool
	{
		return $this->userId === $binding->userId
			&& $this->attemptId === $binding->attemptId
			&& $this->phoneHash === $binding->phoneHash
		;
	}
}
