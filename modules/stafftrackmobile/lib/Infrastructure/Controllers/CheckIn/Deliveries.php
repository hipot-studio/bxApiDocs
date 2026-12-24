<?php

declare(strict_types=1);

namespace Bitrix\StaffTrackMobile\Infrastructure\Controllers\CheckIn;

use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Public\Command\CheckInDto;
use Bitrix\StaffTrack\Public\Command\Delivery\CorrectExecutorMark;
use Bitrix\StaffTrack\Public\Command\Delivery\ExecutorResult;
use Bitrix\StaffTrack\Public\Command\Delivery\SubmitExecutorCheckIn;
use Bitrix\StaffTrack\Public\Provider\Delivery\ExecutorDayProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\ExecutorMobileAvailabilityProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\ExecutorVisitProvider;
use Bitrix\StaffTrack\Public\Services\EmployeeRouteAccessService;
use Bitrix\StaffTrackMobile\Infrastructure\ActionFilters\CheckInToolEnabledFilter;
use Bitrix\StaffTrackMobile\Infrastructure\ActionFilters\IntranetOnlyFilter;
use Bitrix\StaffTrackMobile\Infrastructure\ActionFilters\NewCheckInEnabledFilter;
use Bitrix\StaffTrackMobile\Infrastructure\Controllers\Base;

final class Deliveries extends Base
{
	public const ERROR_UNAVAILABLE = 'STAFFTRACK_DELIVERIES_UNAVAILABLE';
	public const CONTENT_TYPES = [
		null,
		ActionFilter\ContentType::JSON,
		'application/x-www-form-urlencoded',
		'multipart/form-data',
	];

	private const ERROR_INVALID_DATE = 'STAFFTRACK_DELIVERY_FIELD_INVALID';
	private const ERROR_INVALID_RESULT = 'INVALID_DELIVERY_RESULT';
	private const MAX_SUBMIT_BYTES = 65_536;

	public static function isSupported(): bool
	{
		return class_exists(ExecutorMobileAvailabilityProvider::class)
			&& class_exists(ExecutorDayProvider::class)
			&& class_exists(ExecutorVisitProvider::class)
			&& class_exists(ExecutorResult::class)
			&& class_exists(SubmitExecutorCheckIn::class)
			&& class_exists(CorrectExecutorMark::class)
		;
	}

	public static function isAvailableFor(int $actorId): bool
	{
		return self::isSupported()
			&& Feature::isCheckInEnabledBySettings()
			&& (new ExecutorMobileAvailabilityProvider())->isAvailable($actorId)
			&& (new EmployeeRouteAccessService())->isActiveEmployee($actorId)
		;
	}

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new IntranetOnlyFilter(),
			new NewCheckInEnabledFilter(),
			new CheckInToolEnabledFilter(),
			new ActionFilter\ContentType(self::CONTENT_TYPES),
			new ActionFilter\CloseSession(),
		];
	}

	/** @ajaxAction stafftrackmobile.v2.CheckIn.Deliveries.getDay */
	public function getDayAction(?string $date = null): ?array
	{
		$actorId = (int)$this->getCurrentUser()?->getId();
		if (!self::isAvailableFor($actorId))
		{
			return $this->reject(self::ERROR_UNAVAILABLE);
		}
		if ($date !== null && !self::hasDateFormat($date))
		{
			return $this->reject(self::ERROR_INVALID_DATE);
		}

		return $this->respond((new ExecutorDayProvider())->listFor($actorId, $date));
	}

	/** @ajaxAction stafftrackmobile.v2.CheckIn.Deliveries.getVisit */
	public function getVisitAction(int $visitId, string $date): ?array
	{
		$actorId = (int)$this->getCurrentUser()?->getId();
		if (!self::isAvailableFor($actorId))
		{
			return $this->reject(self::ERROR_UNAVAILABLE);
		}
		if (!self::hasDateFormat($date))
		{
			return $this->reject(self::ERROR_INVALID_DATE);
		}

		return $this->respond((new ExecutorVisitProvider())->getFor($actorId, $visitId, $date));
	}

	/** @ajaxAction stafftrackmobile.v2.CheckIn.Deliveries.submit */
	public function submitAction(
		string $requestId,
		array $checkInDto,
		array $uploadedFiles = [],
		?array $delivery = null,
	): ?array
	{
		$actorId = (int)$this->getCurrentUser()?->getId();
		if (!self::isSupported() || !(new EmployeeRouteAccessService())->isActiveEmployee($actorId))
		{
			return $this->reject(self::ERROR_UNAVAILABLE);
		}
		if (
			!self::hasRequestKeyFormat($requestId)
			|| $delivery === null
			|| strlen(serialize([$checkInDto, $uploadedFiles, $delivery])) > self::MAX_SUBMIT_BYTES
		)
		{
			return $this->reject(self::ERROR_INVALID_RESULT);
		}

		if (($delivery['reasonText'] ?? null) !== null && !self::supportsReasonText())
		{
			return $this->reject(self::ERROR_UNAVAILABLE);
		}
		$result = $this->parseDelivery($delivery);
		if ($result === null)
		{
			return $this->reject(self::ERROR_INVALID_RESULT);
		}

		unset($checkInDto['userId'], $checkInDto['dateCreate'], $checkInDto['userTimezone']);
		$dto = CheckInDto::createFromArray($checkInDto);

		return $this->respond((new SubmitExecutorCheckIn())->execute($actorId, $requestId, $dto, $uploadedFiles, $result));
	}

	/** @ajaxAction stafftrackmobile.v2.CheckIn.Deliveries.correct */
	public function correctAction(
		string $requestId,
		int $visitId,
		int $expectedRevision,
		string $status,
		?string $reason = null,
		?string $reasonText = null,
	): ?array
	{
		$actorId = (int)$this->getCurrentUser()?->getId();
		if (!self::isSupported() || !(new EmployeeRouteAccessService())->isActiveEmployee($actorId))
		{
			return $this->reject(self::ERROR_UNAVAILABLE);
		}
		if ($reasonText !== null && !self::supportsReasonText())
		{
			return $this->reject(self::ERROR_UNAVAILABLE);
		}
		if (!self::hasRequestKeyFormat($requestId))
		{
			return $this->reject(self::ERROR_INVALID_RESULT);
		}

		return $this->respond(
			(new CorrectExecutorMark())->execute(
				$actorId, $requestId, $visitId, $expectedRevision, $status, $reason, $reasonText,
			),
		);
	}

	private static function supportsReasonText(): bool
	{
		// @phpstan-ignore function.alreadyNarrowedType (StaffTrack can be updated separately.)
		return method_exists(ExecutorResult::class, 'normalizeReasonText');
	}

	private function parseDelivery(array $delivery): ?ExecutorResult
	{
		$planDate = $delivery['planDate'] ?? null;
		$status = $delivery['status'] ?? null;
		$reason = $delivery['reason'] ?? null;
		$reasonText = $delivery['reasonText'] ?? null;
		$visitId = self::positiveId($delivery['visitId'] ?? null);
		$runId = self::positiveId($delivery['runId'] ?? null);
		$stopId = self::positiveId($delivery['stopId'] ?? null);
		if (
			$visitId === null || $runId === null || $stopId === null
			|| !is_string($planDate) || !self::hasDateFormat($planDate)
			|| !is_string($status) || ($reason !== null && !is_string($reason))
			|| ($reasonText !== null && !is_string($reasonText))
		)
		{
			return null;
		}

		return new ExecutorResult($visitId, $runId, $stopId, $planDate, $status, $reason, $reasonText);
	}

	private static function positiveId(mixed $value): ?int
	{
		if (!is_int($value) && (!is_string($value) || preg_match('/\A[0-9]+\z/', $value) !== 1))
		{
			return null;
		}

		$id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

		return $id === false ? null : $id;
	}

	private static function hasDateFormat(string $date): bool
	{
		return preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date) === 1;
	}

	private static function hasRequestKeyFormat(string $requestId): bool
	{
		return preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $requestId) === 1;
	}

	private function respond(Result $result): ?array
	{
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	private function reject(string $code): null
	{
		$this->addError(new Error($code, $code));

		return null;
	}
}
