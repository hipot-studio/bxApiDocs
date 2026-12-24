<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\CheckIn;

use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Data\AddResult;
use Bitrix\Main\Result;
use Bitrix\Main\Text\Emoji;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Internal\Entity\CheckInSource;
use Bitrix\StaffTrack\Internal\Entity\CheckInType;
use Bitrix\StaffTrack\Internal\Model\CheckInTable;
use Bitrix\StaffTrack\Internal\Repository\Mapper\CheckInMapper;
use Bitrix\StaffTrack\Internals\Exception\InvalidDtoException;
use Bitrix\StaffTrack\Public\Command\CheckIn\AbstractCommand;
use Bitrix\StaffTrack\Public\Command\CheckInDto;
use Bitrix\StaffTrack\Public\Services\DailyStatsUpdater;
use Bitrix\StaffTrack\Public\Services\PointAcceptanceService;

final class ManualCheckInPersistence
{
	public function __construct(
		private readonly CheckInMapper $mapper = new CheckInMapper(),
		private readonly PointAcceptanceService $acceptance = new PointAcceptanceService(),
	)
	{
	}

	public function prepareLinked(
		CheckInDto $dto,
		int $actorId,
		int $profileOffset,
		DateTime $serverTime,
	): Result
	{
		if (!Loader::includeModule('location'))
		{
			return (new Result())->addError(new Error('Module "location" not installed'));
		}

		$linked = clone $dto;
		$linked->setUserId($actorId)
			->setEntityType(CheckInType::MANUAL->value)
			->setSource(CheckInSource::MOBILE->value)
			->setDateCreate($serverTime)
			->setUserTimezone($profileOffset)
			->setDivergent(false)
			->setMessageIds([])
			->setSkipWorkDayStart(true);

		if (!is_finite($linked->latitude) || !is_finite($linked->longitude))
		{
			return (new Result())->addError(
				new Error('Check-in coordinates must be finite', PointAcceptanceService::CODE_INVALID_POINT),
			);
		}

		if (
			!Feature::isGeoEncryptionAvailable()
			&& ($linked->latitude !== 0.0 || $linked->longitude !== 0.0 || ($linked->address ?? '') !== '')
		)
		{
			return (new Result())->addError(new Error(
				'Geo data of a check-in cannot be encrypted on this portal',
				AbstractCommand::ERROR_GEO_ENCRYPTION_UNAVAILABLE,
			));
		}

		$prepared = $this->prepare($linked);
		if (!$prepared->isSuccess())
		{
			return $prepared;
		}

		$linked = $prepared->getData()['dto'];
		$accepted = $this->accept($linked, $serverTime->getTimestamp());
		if (!$accepted->isSuccess())
		{
			return $accepted;
		}

		$this->encodeDescription($linked);

		return $prepared;
	}

	public function prepare(CheckInDto $dto): Result
	{
		$prepared = clone $dto;
		$prepared->setId(0);

		try
		{
			$prepared->validateAdd();
		}
		catch (InvalidDtoException $e)
		{
			return (new Result())->addError(new Error($e->getMessage(), PointAcceptanceService::CODE_INVALID_POINT));
		}

		return (new Result())->setData(['dto' => $prepared]);
	}

	public function accept(CheckInDto $dto, ?int $now = null): Result
	{
		$accepted = $this->acceptance->accept($dto->userId, $dto->userTimezone, [$dto], $now);
		$result = new Result();
		if ($accepted['rejected'] !== [])
		{
			$result->addError(new Error('Check-in point was not accepted', $accepted['rejected'][0]['code']));
		}

		return $result;
	}

	public function encodeDescription(CheckInDto $dto): void
	{
		$dto->description = Emoji::encode($dto->description);
	}

	public function writePrepared(
		CheckInDto $dto,
		Connection $connection,
		bool $omitMissingCoordinates = false,
	): Result
	{
		if (
			$connection !== CheckInTable::getEntity()->getConnection()
			|| !method_exists($connection, 'isTransactionActive')
			|| !$connection->isTransactionActive()
		)
		{
			throw new \LogicException('Check-in persistence requires a transaction on its database connection');
		}

		$timestamp = $dto->dateCreate?->getTimestamp()
			?? throw new \LogicException('Prepared check-in requires creation time');
		$checkIn = $this->mapper->createEntityFromDto($dto);
		if ($omitMissingCoordinates && $dto->latitude === 0.0 && $dto->longitude === 0.0)
		{
			$checkIn->setLatitude(null)->setLongitude(null);
		}

		$saved = $checkIn->save();
		if (!$saved->isSuccess())
		{
			return $saved;
		}

		if (!$saved instanceof AddResult)
		{
			throw new \LogicException('Expected a new check-in');
		}

		$checkInId = (int)$saved->getId();
		$addState = (new DailyStatsUpdater())->applyAdd(
			$dto->userId,
			$checkInId,
			$dto->entityType,
			(string)($dto->description ?? ''),
			(int)($dto->userTimezone ?? 0),
			$timestamp,
			$dto->latitude,
			$dto->longitude,
		);

		return (new Result())->setData(['checkInId' => $checkInId, 'addState' => $addState]);
	}
}
