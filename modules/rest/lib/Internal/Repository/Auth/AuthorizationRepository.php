<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Repository\Auth;

use Bitrix\Main;
use Bitrix\Main\Application;
use Bitrix\Main\Web\Json;
use Bitrix\Rest\Internal\Service\Admission\AdmissionOutcomeDto;
use Bitrix\Rest\Internal\Service\Security\SecurityAuditLogger;

class AuthorizationRepository
{
	protected const LOCK_LIMIT = 0;

	private const CACHE_ID = 'rest_auth_log';
	private const CACHE_TTL = 3600;
	private const ADMISSION_FINGERPRINT_LENGTH = 12;
	private Main\Data\ManagedCache $managedCache;
	private SecurityAuditLogger $securityAuditLogger;

	public function __construct(?SecurityAuditLogger $securityAuditLogger = null)
	{
		$this->managedCache = Application::getInstance()->getManagedCache();
		$this->securityAuditLogger = $securityAuditLogger ?? new SecurityAuditLogger();
	}

	public function saveAuthorization(
		int $userId,
		string $applicationType,
		int $applicationId,
		Main\Type\DateTime $time,
		?AdmissionOutcomeDto $admission = null,
	): void
	{
		$admissionData = $admission?->toArray();
		$cacheId = $this->getCacheId($userId, $applicationType, $applicationId, $time);
		if ($admissionData !== null)
		{
			$cacheId .= '_' . $this->getAdmissionFingerprint($admissionData);
		}

		$cacheIsSet = $this->managedCache->read(static::CACHE_TTL, $cacheId) === true;

		if ($cacheIsSet)
		{
			return;
		}

		if (!$this->lock($cacheId))
		{
			return;
		}

		try
		{
			$this->logUserAuthorized($userId, $applicationType, $applicationId, $time, $admissionData);
			$this->managedCache->setImmediate($cacheId, 'Y');
		}
		finally
		{
			$this->unlock($cacheId);
		}
	}

	private function logUserAuthorized(
		int $userId,
		string $applicationType,
		int $applicationId,
		Main\Type\DateTime $time,
		?array $admissionData,
	): void
	{
		try
		{
			$this->securityAuditLogger->logUserAuthorized(
				userId: $userId,
				applicationType: $applicationType,
				applicationId: $applicationId,
				timePeriod: $time->format('Y-m-d H'),
				admission: $admissionData,
			);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
	}

	private function lock(string $cacheId): bool
	{
		$connection = Application::getConnection();

		return $connection->lock($cacheId, self::LOCK_LIMIT);
	}

	private function unlock(string $cacheId): void
	{
		$connection = Application::getConnection();

		$connection->unlock($cacheId);
	}

	private function getCacheId(int $userId, string $applicationType, int $applicationId, Main\Type\DateTime $time): string
	{
		return static::CACHE_ID . '_' . $userId . '_' . $applicationType . '_' . $applicationId . '_' . $time->format('Y-m-d H');
	}

	private function getAdmissionFingerprint(array $admissionData): string
	{
		return substr(md5(Json::encode($admissionData)), 0, self::ADMISSION_FINGERPRINT_LENGTH);
	}
}
