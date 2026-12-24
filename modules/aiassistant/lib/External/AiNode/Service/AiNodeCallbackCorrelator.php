<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Service;

use Bitrix\AiAssistant\External\AiNode\Dto\CallbackCorrelation;
use Bitrix\AiAssistant\External\AiNode\Enum\CallbackSignatureStatus;
use Bitrix\AiAssistant\Request\Service\Authentication\RequestSignerService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Security\Sign\BadSignatureException;

/**
 * Binds an AI node error callback to its request: by the signed body uuid of a provider error,
 * otherwise by `rid` from the callback address confirmed with its `rsig`.
 */
final class AiNodeCallbackCorrelator
{
	private const LOG_VALUE_PATTERN = '/^[A-Za-z0-9._:-]{1,128}$/';

	private readonly RequestSignerService $requestSigner;
	private readonly AiNodeCallbackSignatureService $signature;

	public function __construct(
		?RequestSignerService $requestSigner = null,
		?AiNodeCallbackSignatureService $signature = null,
	)
	{
		$this->requestSigner = $requestSigner ?? ServiceLocator::getInstance()->get(RequestSignerService::class);
		$this->signature = $signature ?? ServiceLocator::getInstance()->get(AiNodeCallbackSignatureService::class);
	}

	public function correlate(mixed $bodyUuid, ?string $rid, ?string $rsig): CallbackCorrelation
	{
		$bodyRequestId = $this->unsignBodyUuid($bodyUuid);
		$bodyUuidRejected = $bodyRequestId === null && $bodyUuid !== null && $bodyUuid !== '';
		$queryStatus = $this->verifyQuery($rid, $rsig);

		if ($bodyRequestId !== null)
		{
			if ($queryStatus === CallbackSignatureStatus::Valid && $rid !== $bodyRequestId)
			{
				return new CallbackCorrelation(null, null, CallbackCorrelation::REASON_CONFLICT);
			}

			return new CallbackCorrelation($bodyRequestId, CallbackCorrelation::SOURCE_BODY, null);
		}

		if ($queryStatus === CallbackSignatureStatus::Valid)
		{
			return new CallbackCorrelation($rid, CallbackCorrelation::SOURCE_QUERY, null, $bodyUuidRejected);
		}

		$reason = match ($queryStatus)
		{
			CallbackSignatureStatus::Expired => CallbackCorrelation::REASON_EXPIRED,
			CallbackSignatureStatus::Invalid => CallbackCorrelation::REASON_INVALID,
			// A forged body uuid is reported as such even when the address carries nothing.
			null => $bodyUuidRejected ? CallbackCorrelation::REASON_INVALID : CallbackCorrelation::REASON_MISSING,
		};

		return new CallbackCorrelation(null, null, $reason, $bodyUuidRejected);
	}

	/**
	 * Queue headers and an unconfirmed `rid` are untrusted: only a value of a safe format goes to
	 * the log, otherwise its length.
	 */
	public function buildLogContext(?string $cuetTaskId, ?string $traceId, ?string $unverifiedRid = null): array
	{
		$context = [];
		$values = ['cuetTaskId' => $cuetTaskId, 'traceId' => $traceId, 'unverifiedRid' => $unverifiedRid];
		foreach ($values as $name => $value)
		{
			if ($value === null || $value === '')
			{
				continue;
			}

			if (preg_match(self::LOG_VALUE_PATTERN, $value) === 1)
			{
				$context[$name] = $value;
			}
			else
			{
				$context[$name . 'Length'] = strlen($value);
			}
		}

		return $context;
	}

	private function unsignBodyUuid(mixed $bodyUuid): ?string
	{
		if (!is_string($bodyUuid) || $bodyUuid === '')
		{
			return null;
		}

		try
		{
			$requestId = $this->requestSigner->unsignSessionId($bodyUuid);
		}
		catch (BadSignatureException)
		{
			return null;
		}

		return $requestId !== '' ? $requestId : null;
	}

	private function verifyQuery(?string $rid, ?string $rsig): ?CallbackSignatureStatus
	{
		if ($rid === null || $rid === '' || $rsig === null || $rsig === '')
		{
			return null;
		}

		return $this->signature->verify($rid, $rsig);
	}
}
