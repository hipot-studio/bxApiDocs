<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Provider\AiLimits;

use Bitrix\Vibecodeconnector\Public\Dto\AiLimits\CompanyQuotaDetails;
use Bitrix\Vibecodeconnector\Public\Dto\AiLimits\PortalQuotaDetails;
use Bitrix\Vibecodeconnector\Public\Dto\AiLimits\QuotaDetailsUnavailableReason;
use Bitrix\Vibecodeconnector\Public\Dto\AiLimits\SeatQuotaDetails;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AiLimitsReader;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\PlatformDate;

/** Reads the platform answer once. Caching, retry pauses and timeouts belong to the reader. */
class AiLimitsDetailsProvider
{
	public function __construct(private ?AiLimitsReader $reader = null)
	{
	}

	private function getReader(): AiLimitsReader
	{
		return $this->reader ??= ServiceLocator::getInstance()->get(AiLimitsReader::class);
	}

	/**
	 * @param int $userId the payer id the server-side caller determined; never taken from a request
	 */
	public function forUser(int $userId): SeatQuotaDetails|QuotaDetailsUnavailableReason
	{
		try
		{
			$answer = $this->getReader()->getUser($userId);
		}
		catch (\Throwable)
		{
			return QuotaDetailsUnavailableReason::NoAnswer;
		}

		return $answer === null
			? QuotaDetailsUnavailableReason::NoAnswer
			: SeatQuotaDetails::fromPlatformData($answer);
	}

	public function forCompany(): ?CompanyQuotaDetails
	{
		$answer = $this->readPortal();

		return $answer === null ? null : CompanyQuotaDetails::fromPlatformData($answer);
	}

	/** @return array{mode: string, version: int, checkedAt: int}|null */
	public function getCompanyEnforcement(): ?array
	{
		$answer = $this->readPortal();
		$mode = $answer['enforcement']['company']['mode'] ?? null;
		$version = $answer['enforcement']['company']['requested']['version'] ?? $answer['version'] ?? null;
		$checkedAt = PlatformDate::parse($answer['actualAt'] ?? null)?->getTimestamp();
		if (!in_array($mode, ['ENFORCED', 'OBSERVED'], true) || !is_int($version) || $checkedAt === null)
		{
			return null;
		}

		return ['mode' => $mode === 'ENFORCED' ? 'COMPANY' : 'LEGACY', 'version' => $version, 'checkedAt' => $checkedAt];
	}

	public function forPortal(): PortalQuotaDetails|QuotaDetailsUnavailableReason
	{
		$answer = $this->readPortal();

		return $answer === null
			? QuotaDetailsUnavailableReason::NoAnswer
			: PortalQuotaDetails::fromPlatformData($answer);
	}

	private function readPortal(): ?array
	{
		try
		{
			return $this->getReader()->getPortal();
		}
		catch (\Throwable)
		{
			return null;
		}
	}
}
