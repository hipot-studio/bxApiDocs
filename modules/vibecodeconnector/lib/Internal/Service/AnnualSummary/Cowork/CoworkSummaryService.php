<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AnnualSummary\Cowork;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Result;
use Bitrix\Vibecodeconnector\Internal\Entity\AnnualSummary\CoworkYearSummary;
use Bitrix\Vibecodeconnector\Internal\Integration\Socialservices\NetworkService;
use Bitrix\Vibecodeconnector\Internal\Service\Diagnostic\CoworkAnnualSummaryLog;
use Bitrix\Vibecodeconnector\Internal\Service\Endpoint\BaseEndpointProvider;
use Bitrix\Vibecodeconnector\Internal\Service\Registration\RegistrationService;

final class CoworkSummaryService
{
	public const REASON_NETWORK = 'network';
	public const REASON_RESPONSE_TOO_LARGE = 'response_too_large';
	public const REASON_HTTP_408 = 'http_408';
	public const REASON_HTTP_429 = 'http_429';
	public const REASON_HTTP_4XX = 'http_4xx';
	public const REASON_HTTP_5XX = 'http_5xx';
	public const REASON_INVALID_RESPONSE = 'invalid_response';
	public const REASON_NOT_LOADED = 'not_loaded';
	public const NO_DATA_CODE = 'NO_DATA';

	private const CODES_WITHOUT_REASON = ['WRONG_SERVER_RESPONSE', 'PROTOCOL_ERROR'];
	private const HTTP_OK = 200;
	private const TECH_BASE_URL = 'https://vibecode.bitrix24.tech';

	private readonly \Closure $isRegistered;
	private readonly \Closure $createClient;

	public function __construct(
		?\Closure $isRegistered = null,
		?\Closure $createClient = null,
		private readonly CoworkSummaryResponseParser $parser = new CoworkSummaryResponseParser(),
		private readonly CoworkSummaryCache $successCache = new CoworkSummaryCache(),
		private readonly CoworkFailureCache $failureCache = new CoworkFailureCache(),
		private readonly CoworkAnnualSummaryLog $log = new CoworkAnnualSummaryLog(),
		private readonly NetworkService $networkService = new NetworkService(),
	)
	{
		$this->isRegistered = $isRegistered ?? self::isPortalRegistered(...);
		$this->createClient = $createClient ?? self::createDefaultClient(...);
	}

	private static function isPortalRegistered(): bool
	{
		return ServiceLocator::getInstance()->get(RegistrationService::class)->isRegistered();
	}

	private static function createDefaultClient(string $baseUrl): CoworkSummaryClient
	{
		return new CoworkSummaryClient($baseUrl);
	}

	public function fetchYear(int $year, array $userIds): CoworkSummaryOutcome
	{
		$baseUrl = (new BaseEndpointProvider())->getBaseUrl();
		if (!$this->isAccessAllowed($baseUrl))
		{
			return CoworkSummaryOutcome::empty();
		}

		if ($this->failureCache->isAlive($year))
		{
			return CoworkSummaryOutcome::empty();
		}

		$cachedRows = $this->successCache->get($year, $userIds);
		if ($cachedRows !== null)
		{
			return CoworkSummaryOutcome::data($cachedRows);
		}

		return $this->fetchFromNetwork($baseUrl, $year, $userIds);
	}

	private function isAccessAllowed(string $baseUrl): bool
	{
		if (($this->isRegistered)())
		{
			return true;
		}

		return $this->networkService->isCloudPortal() && $this->isTechBaseUrl($baseUrl);
	}

	private function isTechBaseUrl(string $baseUrl): bool
	{
		return strtolower(rtrim($baseUrl, '/')) === self::TECH_BASE_URL;
	}

	private function fetchFromNetwork(string $baseUrl, int $year, array $userIds): CoworkSummaryOutcome
	{
		$client = ($this->createClient)($baseUrl);
		$result = $client->fetch($year);

		$summary = $result->isSuccess() ? $this->parseOrNull($result, $year) : null;
		if ($summary !== null && $summary->loaded)
		{
			$this->successCache->set($year, $summary->users);

			return CoworkSummaryOutcome::data(array_intersect_key($summary->users, array_flip($userIds)));
		}

		if ($this->findRemoteErrorCode($result) === self::NO_DATA_CODE)
		{
			$this->failureCache->write($year, CoworkFailureCache::NO_DATA_LIFETIME);

			return CoworkSummaryOutcome::empty();
		}

		$reason = $this->resolveFailureReason($client, $result, $summary);
		$this->failureCache->write($year);
		$this->log->recordFailure($year, $reason, $client->getLastHttpStatus());

		return CoworkSummaryOutcome::empty();
	}

	private function parseOrNull(Result $result, int $year): ?CoworkYearSummary
	{
		try
		{
			return $this->parser->parse($result->getData(), $year);
		}
		catch (\UnexpectedValueException)
		{
			return null;
		}
	}

	private function resolveFailureReason(
		CoworkSummaryClient $client,
		Result $result,
		?CoworkYearSummary $summary,
	): string
	{
		if ($client->isLastResponseTooLarge())
		{
			return self::REASON_RESPONSE_TOO_LARGE;
		}

		if ($client->isLastRequestFailed())
		{
			return self::REASON_NETWORK;
		}

		$code = $this->findRemoteErrorCode($result);
		if ($code !== null)
		{
			return $code;
		}

		$status = (int)$client->getLastHttpStatus();
		if ($status === self::HTTP_OK)
		{
			return $summary === null ? self::REASON_INVALID_RESPONSE : self::REASON_NOT_LOADED;
		}

		return $this->reasonForHttpStatus($status);
	}

	private function findRemoteErrorCode(Result $result): ?string
	{
		foreach ($result->getErrors() as $error)
		{
			$code = (string)$error->getCode();
			if ($code !== '' && !in_array($code, self::CODES_WITHOUT_REASON, true))
			{
				return $code;
			}
		}

		return null;
	}

	private function reasonForHttpStatus(int $status): string
	{
		return match (true)
		{
			$status === 408 => self::REASON_HTTP_408,
			$status === 429 => self::REASON_HTTP_429,
			$status >= 400 && $status < 500 => self::REASON_HTTP_4XX,
			$status >= 500 && $status < 600 => self::REASON_HTTP_5XX,
			default => self::REASON_INVALID_RESPONSE,
		};
	}
}
