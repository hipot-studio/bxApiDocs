<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Office;

use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Repository\OfficeRepository;
use Bitrix\StaffTrack\Internal\Service\Office\OfficeNetworkGuard;

class ForgetOfficeNetwork
{
	private OfficeNetworkGuard $guard;
	private OfficeRepository $repository;

	public function __construct(
		private readonly int $userId,
		?OfficeNetworkGuard $guard = null,
		?OfficeRepository $repository = null,
	)
	{
		$this->guard = $guard ?? new OfficeNetworkGuard();
		$this->repository = $repository ?? new OfficeRepository();
	}

	public function execute(int $officeId): Result
	{
		$denied = $this->guard->check($this->userId, $officeId);
		if ($denied !== null)
		{
			return (new Result())->addError($denied);
		}

		return $this->repository->setNetworks($officeId, []);
	}
}
