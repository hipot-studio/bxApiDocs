<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Access\OfficeCustody;
use Bitrix\StaffTrack\Dictionary\OfficeErrorCode;
use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Internal\Repository\OfficeRepository;
use Bitrix\StaffTrack\Internal\Service\Office\OfficeNetworkDistance;
use Bitrix\StaffTrack\Internal\Service\Office\OfficeNetworkGuard;
use Bitrix\StaffTrack\Internal\Service\Office\OfficeNetworkMatcher;

class OfficeNetworkProvider
{
	private OfficeNetworkGuard $guard;
	private OfficeRepository $repository;
	private OfficeNetworkMatcher $matcher;
	private OfficeNetworkDistance $distance;

	public function __construct(
		private readonly int $userId,
		?OfficeNetworkGuard $guard = null,
		?OfficeRepository $repository = null,
		?OfficeNetworkDistance $distance = null,
	)
	{
		$this->guard = $guard ?? new OfficeNetworkGuard();
		$this->repository = $repository ?? new OfficeRepository();
		$this->matcher = new OfficeNetworkMatcher();
		$this->distance = $distance ?? new OfficeNetworkDistance();
	}

	public function getState(int $officeId, string $clientAddress): Result
	{
		$denied = $this->guard->check($this->userId, $officeId);
		if ($denied !== null)
		{
			return (new Result())->addError($denied);
		}

		$networks = $this->repository->getNetworks($officeId);

		return (new Result())->setData([
			'connected' => $networks !== [],
			'inOffice' => $this->matcher->findMatch($clientAddress, $networks) !== null,
			'networks' => $networks,
		]);
	}

	public function checkDistance(string $clientAddress, float $latitude, float $longitude): Result
	{
		if (!$this->canCheckDistance())
		{
			return (new Result())->addError(
				new Error('Access to the network of the office denied', OfficeErrorCode::ACCESS_DENIED),
			);
		}

		$address = $this->matcher->normalizeAddress($clientAddress);
		$isFar = $address !== null
			&& !$this->matcher->isPrivate($address)
			&& $this->distance->isFar($address, $latitude, $longitude)
		;

		return (new Result())->setData(['far' => $isFar]);
	}

	protected function canCheckDistance(): bool
	{
		return $this->userId > 0
			&& Feature::isWebPresenceFlagEnabled()
			&& OfficeCustody::getInstance()->isMember($this->userId)
		;
	}
}
