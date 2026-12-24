<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Office;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Integration\Main\IpGeoLocator;
use Bitrix\StaffTrack\Internal\Repository\OfficeRepository;
use Bitrix\StaffTrack\Internal\Service\Office\OfficeNetworkDistance;
use Bitrix\StaffTrack\Internal\Service\Office\OfficeNetworkGuard;
use Bitrix\StaffTrack\Internal\Service\Office\OfficeNetworkMatcher;

class RememberOfficeNetwork
{
	public const ERROR_UNKNOWN_ADDRESS = 'STAFFTRACK_OFFICE_NETWORK_UNKNOWN_ADDRESS';
	public const ERROR_LOCAL_ADDRESS = 'STAFFTRACK_OFFICE_NETWORK_LOCAL_ADDRESS';
	public const ERROR_FAR_ADDRESS = 'STAFFTRACK_OFFICE_NETWORK_FAR_ADDRESS';
	public const FAR_ADDRESS_METERS = OfficeNetworkDistance::FAR_METERS;

	private OfficeNetworkGuard $guard;
	private OfficeRepository $repository;
	private OfficeNetworkMatcher $matcher;
	private OfficeNetworkDistance $distance;

	public function __construct(
		private readonly int $userId,
		?OfficeNetworkGuard $guard = null,
		?OfficeRepository $repository = null,
		?IpGeoLocator $locator = null,
	)
	{
		$this->guard = $guard ?? new OfficeNetworkGuard();
		$this->repository = $repository ?? new OfficeRepository();
		$this->matcher = new OfficeNetworkMatcher();
		$this->distance = new OfficeNetworkDistance($locator);
	}

	public function execute(int $officeId, string $clientAddress, bool $farConfirmed = false): Result
	{
		$denied = $this->guard->check($this->userId, $officeId);
		if ($denied !== null)
		{
			return (new Result())->addError($denied);
		}

		$address = $this->matcher->normalizeAddress($clientAddress);
		if ($address === null)
		{
			return (new Result())->addError(new Error('The address of the request is unknown', self::ERROR_UNKNOWN_ADDRESS));
		}

		if ($this->matcher->isPrivate($address))
		{
			return (new Result())->addError(new Error('The address of the request is local', self::ERROR_LOCAL_ADDRESS));
		}

		if (!$farConfirmed && $this->isFarFromOffice($officeId, $address))
		{
			return (new Result())->addError(
				new Error('The address of the request is far from the office', self::ERROR_FAR_ADDRESS),
			);
		}

		$networks = $this->repository->getNetworks($officeId);
		$networks[] = (string)$this->matcher->networkOf($address);

		return $this->repository->setNetworks($officeId, $networks);
	}

	private function isFarFromOffice(int $officeId, string $address): bool
	{
		$office = $this->repository->getById($officeId);
		if ($office === null)
		{
			return false;
		}

		return $this->distance->isFar($address, (float)$office->getLatitude(), (float)$office->getLongitude());
	}
}
