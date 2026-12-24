<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UserTable;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\AbstractRestController;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Exception\RestAccessDeniedException;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Exception\RestNotFoundException;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\RestFeatureAvailability;
use Bitrix\StaffTrack\Public\Provider\CheckInPeriod\LocalPeriod;
use Bitrix\StaffTrack\Public\Provider\CheckInRestAvailabilityProvider;
use Bitrix\StaffTrack\Public\Provider\DepartmentProvider;

abstract class AbstractCheckInRestController extends AbstractRestController
{
	public const ACCESS_DENIED_REASON = 'CHECK_IN_EMPLOYEE';
	public const EXTERNAL_CALLER_REASON = 'CHECK_IN_EXTERNAL';

	private const PERIOD_PHRASE_BY_CODE = [
		LocalPeriod::ERROR_INVALID_DATE => 'STAFFTRACK_REST_CHECK_IN_PERIOD_INVALID_DATE',
		LocalPeriod::ERROR_PERIOD_ORDER => 'STAFFTRACK_REST_CHECK_IN_PERIOD_ORDER',
		LocalPeriod::ERROR_PERIOD_TOO_LONG => 'STAFFTRACK_REST_CHECK_IN_PERIOD_TOO_LONG',
	];


	protected function getFeatureAvailability(): RestFeatureAvailability
	{
		return new CheckInRestAvailability($this->getAvailabilityProvider());
	}

	protected function getExternalCallerRefusalReason(): string
	{
		return self::EXTERNAL_CALLER_REASON;
	}

	protected function getAvailabilityProvider(): CheckInRestAvailabilityProvider
	{
		return new CheckInRestAvailabilityProvider();
	}

	/**
	 * @throws RestNotFoundException
	 * @throws RestAccessDeniedException
	 */
	protected function assertEmployeeReadable(int $userId): int
	{
		if ($userId <= 0 || !$this->userExists($userId))
		{
			throw new RestNotFoundException(max(0, $userId));
		}

		if (!$this->canReadCheckInsOf($this->getCurrentUserId(), $userId))
		{
			throw new RestAccessDeniedException(self::ACCESS_DENIED_REASON);
		}

		return $userId;
	}

	/**
	 * @return int[]
	 * @throws RestNotFoundException
	 * @throws RestAccessDeniedException
	 */
	protected function resolveEmployeeIds(?int $userId): array
	{
		if ($userId === null)
		{
			return $this->getReadableUserIds($this->getCurrentUserId());
		}

		return [$this->assertEmployeeReadable($userId)];
	}

	/**
	 * @return int[]
	 */
	protected function getReadableUserIds(int $readerUserId): array
	{
		return DepartmentProvider::getCheckInReadableUserIds($readerUserId);
	}

	/**
	 * @throws RequestValidationException
	 */
	protected function parsePeriod(string $dateFrom, string $dateTo): LocalPeriod
	{
		$result = LocalPeriod::parse($dateFrom, $dateTo);

		if (!$result->isSuccess())
		{
			$errors = [];
			foreach ($result->getErrors() as $error)
			{
				$phraseCode = self::PERIOD_PHRASE_BY_CODE[$error->getCode()] ?? null;
				$message = $phraseCode === null ? null : Loc::getMessage($phraseCode);
				$errors[] = new Error(
					(string)($message ?? $error->getMessage()),
					(string)($error->getCustomData()['field'] ?? ''),
				);
			}

			throw new RequestValidationException($errors);
		}

		return $result->getData()['period'];
	}

	/**
	 * @throws RequestValidationException
	 */
	protected function throwValidation(string $field, string $message): never
	{
		throw new RequestValidationException([new Error($message, $field)]);
	}

	protected function userExists(int $userId): bool
	{
		return UserTable::getCount(['=ID' => $userId]) > 0;
	}

	protected function canReadCheckInsOf(int $readerUserId, int $employeeUserId): bool
	{
		return DepartmentProvider::canReadCheckInsOf($readerUserId, $employeeUserId);
	}
}
