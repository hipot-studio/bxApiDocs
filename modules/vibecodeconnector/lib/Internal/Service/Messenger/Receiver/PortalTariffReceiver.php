<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Messenger\Receiver;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Messenger\Entity\MessageInterface;
use Bitrix\Main\Messenger\Internals\Exception\Receiver\RecoverableMessageException;
use Bitrix\Main\Messenger\Internals\Exception\Receiver\UnprocessableMessageException;
use Bitrix\Main\Messenger\Internals\Exception\Receiver\UnrecoverableMessageException;
use Bitrix\Main\Messenger\Receiver\AbstractReceiver;
use Bitrix\Vibecodeconnector\Internal\Config\Feature\PortalTariffEvents;
use Bitrix\Vibecodeconnector\Internal\Config\Feature\PortalMarketSubscriptionEvents;
use Bitrix\Vibecodeconnector\Internal\Entity\User\UserEventTarget;
use Bitrix\Vibecodeconnector\Internal\Service\Messenger\Message\PortalTariffMessage;
use Bitrix\Vibecodeconnector\Internal\Service\Messenger\Message\PortalMarketSubscriptionMessage;
use Bitrix\Vibecodeconnector\Internal\Service\User\UserEventRateLimiter;
use Bitrix\Vibecodeconnector\Internal\Service\User\UserEventRetryPolicy;
use Bitrix\Vibecodeconnector\Internal\Service\User\UserEventTargetProvider;
use Bitrix\Vibecodeconnector\Internal\Service\Portal\Vibecode\PortalTariffClient;

class PortalTariffReceiver extends AbstractReceiver
{
	private const LIFETIME_SECONDS = 86400;
	private const PREPARE_RETRY_DELAY_SECONDS = 1;

	public function __construct(
		private readonly UserEventTargetProvider $targetProvider = new UserEventTargetProvider(),
		private readonly UserEventRateLimiter $rateLimiter = new UserEventRateLimiter(),
		private readonly UserEventRetryPolicy $retryPolicy = new UserEventRetryPolicy(),
	) {
	}

	protected function process(MessageInterface $message): void
	{
		if (!$message instanceof PortalTariffMessage && !$message instanceof PortalMarketSubscriptionMessage)
		{
			throw new UnprocessableMessageException($message);
		}

		$enabled = $message instanceof PortalMarketSubscriptionMessage
			? $this->isSubscriptionEnabled()
			: $this->isEnabled()
		;
		if (!$enabled)
		{
			return;
		}

		$target = $this->resolveTarget($message->pairingIss);
		if ($target === null)
		{
			return;
		}

		$now = $this->getCurrentTime();
		if ($message->firstAttemptAt === null)
		{
			if ($now >= $message->enqueuedAt + self::LIFETIME_SECONDS)
			{
				throw new UnrecoverableMessageException(
					'Portal tariff event delivery window expired before first attempt',
				);
			}

			$message->firstAttemptAt = $now;
			$message->attemptCount = 1;
			$message->attemptPrepared = true;

			throw new RecoverableMessageException(
				message: 'Portal tariff event attempt was prepared',
				retryDelay: self::PREPARE_RETRY_DELAY_SECONDS,
			);
		}

		$deadline = $message->firstAttemptAt + self::LIFETIME_SECONDS;
		if ($now >= $deadline)
		{
			throw new UnrecoverableMessageException('Portal tariff event delivery window expired');
		}

		$rateLimitDelay = $this->rateLimiter->reserve($message->pairingIss, $now);
		if ($rateLimitDelay > 0)
		{
			throw new RecoverableMessageException(
				message: 'Portal tariff event rate limit is unavailable',
				retryDelay: $rateLimitDelay,
			);
		}

		if ($message->attemptPrepared)
		{
			$message->attemptPrepared = false;
		}
		else
		{
			$message->attemptCount++;
		}

		try
		{
			$client = $this->createClient($target->endpointUrl);
			$result = $client->sendEvent($message);
		}
		catch (\Throwable)
		{
			$this->retry($deadline, $now, null);
		}

		if (!$result->isSuccess())
		{
			$this->handleFailedResult($client, $result->getErrors(), $deadline, $now);
		}

		$data = $result->getData();
		$accepted = $data['accepted'] ?? null;
		$skipped = $data['skipped'] ?? null;
		if (
			!is_int($accepted)
			|| !is_int($skipped)
			|| $accepted < 0
			|| $skipped < 0
			|| $accepted + $skipped !== 1
		)
		{
			$this->retry(
				$deadline,
				$now,
				null,
			);
		}
	}

	protected function isEnabled(): bool
	{
		return Feature::isEnabled(PortalTariffEvents::class);
	}

	protected function isSubscriptionEnabled(): bool
	{
		return Feature::isEnabled(PortalMarketSubscriptionEvents::class);
	}

	protected function resolveTarget(string $iss): ?UserEventTarget
	{
		return $this->targetProvider->resolve($iss);
	}

	protected function getCurrentTime(): int
	{
		return time();
	}

	protected function createClient(string $endpointUrl): PortalTariffClient
	{
		return new PortalTariffClient($endpointUrl);
	}

	/**
	 * @param \Bitrix\Main\Error[] $errors
	 */
	private function handleFailedResult(
		PortalTariffClient $client,
		array $errors,
		int $deadline,
		int $now,
	): void {
		$httpStatus = $client->getLastHttpStatus();
		if ($httpStatus === null || $httpStatus !== 200)
		{
			$this->retry($deadline, $now, null);
		}

		$firstError = $errors[0] ?? null;
		$errorCode = $firstError !== null ? (string)$firstError->getCode() : 'PROTOCOL_ERROR';
		if ($errorCode === 'INVALID_PAYLOAD')
		{
			throw new UnrecoverableMessageException('Invalid portal.event payload');
		}

		$retryAfterSeconds = null;
		if ($errorCode === 'RATE_LIMITED')
		{
			$customData = $firstError?->getCustomData();
			$retryAfterSeconds = is_array($customData) ? ($customData['retryAfterSeconds'] ?? null) : null;
		}

		$this->retry(
			$deadline,
			$now,
			$retryAfterSeconds,
		);
	}

	private function retry(
		int $deadline,
		int $now,
		mixed $retryAfterSeconds,
	): never {
		throw new RecoverableMessageException(
			message: 'Portal tariff event delivery will be retried',
			retryDelay: $this->retryPolicy->getRetryDelay($retryAfterSeconds, $now, $deadline),
		);
	}
}
