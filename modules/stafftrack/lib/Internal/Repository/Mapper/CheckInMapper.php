<?php

namespace Bitrix\StaffTrack\Internal\Repository\Mapper;

use Bitrix\StaffTrack\Internal\Entity\CheckInSource;
use Bitrix\StaffTrack\Internal\Model\CheckIn;
use Bitrix\StaffTrack\Public\Command\CheckInDto;

class CheckInMapper
{
	public function createEntityFromDto(CheckInDto $checkInDto): CheckIn
	{
		$checkIn = (new CheckIn(false))
			->setUserId($checkInDto->userId)
			->setEntityType($checkInDto->entityType)
			// @phpstan-ignore argument.type (the CryptoField takes a float, meta/orm.php types it as string)
			->setLatitude($checkInDto->latitude)
			// @phpstan-ignore argument.type (the CryptoField takes a float, meta/orm.php types it as string)
			->setLongitude($checkInDto->longitude)
			->setDescription($checkInDto->description)
			->setAddress($checkInDto->address)
			// @phpstan-ignore argument.type (JsonField takes an array, meta/orm.php types it as string)
			->setMessageIds($checkInDto->messageIds)
			->setUserTimezone($checkInDto->userTimezone)
			// @phpstan-ignore argument.type (JsonField takes an array, meta/orm.php types it as string)
			->setFileIds($checkInDto->fileIds)
			->setSource($checkInDto->source)
			->set('DIVERGENT', $checkInDto->divergent)
			->set('OFFICE_ID', $checkInDto->officeId)
		;

		if (!empty($checkInDto->id))
		{
			$checkIn->setId($checkInDto->id);
		}

		if ($checkInDto->dateCreate !== null)
		{
			$checkIn->setDateCreate($checkInDto->dateCreate);
		}

		return $checkIn;
	}

	public static function createDtoFromEntity(CheckIn $checkIn): CheckInDto
	{
		$latitude = $checkIn->getLatitude();
		$longitude = $checkIn->getLongitude();
		$officeId = $checkIn->get('OFFICE_ID');

		return (new CheckInDto())
			->setId($checkIn->getId())
			->setUserId($checkIn->getUserId())
			->setDateCreate($checkIn->getDateCreate())
			->setEntityType($checkIn->getEntityType())
			->setLatitude($latitude !== null ? (float)$latitude : 0.0)
			->setLongitude($longitude !== null ? (float)$longitude : 0.0)
			->setDescription($checkIn->getDescription())
			->setAddress($checkIn->getAddress())
			// @phpstan-ignore argument.type (JsonField gives an array, meta/orm.php types it as string)
			->setMessageIds($checkIn->getMessageIds())
			->setUserTimezone($checkIn->getUserTimezone())
			// @phpstan-ignore argument.type (JsonField gives an array, meta/orm.php types it as string)
			->setFileIds($checkIn->getFileIds())
			->setSource($checkIn->getSource() ?? CheckInSource::MOBILE->value)
			->setDivergent($checkIn->get('DIVERGENT') === true)
			->setOfficeId($officeId !== null ? (int)$officeId : null)
		;
	}
}
