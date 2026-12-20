<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\Security;

use Bitrix\Intranet\Internal\Entity\Otp\SmsSendBinding;
use Bitrix\Intranet\Internal\Entity\Otp\SmsSendState;
use Bitrix\Intranet\Internal\Enum\Otp\SmsSendOutcome;
use Bitrix\Security\Mfa\Otp;

/**
 * Keeps the state among the deferred parameters of the login attempt, so it ends together with the attempt.
 */
final class DeferredSmsSendStateRepository
{
	private const KEY = 'INTRANET_SMS_SEND_STATE';
	private const VERSION = 1;

	public function find(SmsSendBinding $binding): ?SmsSendState
	{
		$params = Otp::getDeferredParams();
		$snapshot = is_array($params) ? ($params[self::KEY] ?? null) : null;
		if (
			!is_array($snapshot)
			|| ($snapshot['version'] ?? null) !== self::VERSION
			|| ($snapshot['userId'] ?? null) !== $binding->userId
			|| ($snapshot['attemptId'] ?? null) !== $binding->attemptId
			|| ($snapshot['phoneHash'] ?? null) !== $binding->phoneHash
			|| !array_key_exists('resendAt', $snapshot)
		)
		{
			return null;
		}

		$outcome = is_string($snapshot['outcome'] ?? null) ? SmsSendOutcome::tryFrom($snapshot['outcome']) : null;
		$resendAt = $snapshot['resendAt'];
		if ($outcome === null || ($resendAt !== null && (!is_int($resendAt) || $resendAt < 0)))
		{
			return null;
		}

		return new SmsSendState($outcome, $resendAt);
	}

	public function save(SmsSendBinding $binding, SmsSendState $state): void
	{
		// The native sender updates these parameters, so the state is always added to their current value.
		$params = Otp::getDeferredParams();
		if (!is_array($params))
		{
			return;
		}

		$params[self::KEY] = [
			'version' => self::VERSION,
			'userId' => $binding->userId,
			'attemptId' => $binding->attemptId,
			'phoneHash' => $binding->phoneHash,
			...$state->toArray(),
		];
		Otp::setDeferredParams($params);
	}
}
