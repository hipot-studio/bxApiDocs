<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\ImplementationSection;

use Bitrix\Intranet\Internal\Repository\ImplementationSection\PortalStateRepository;
use Bitrix\Main\Result;

class SelectSetupPathHandler
{
	private readonly PortalStateRepository $storage;

	public function __construct(?PortalStateRepository $storage = null)
	{
		$this->storage = $storage ?? new PortalStateRepository();
	}

	public function __invoke(SelectSetupPathCommand $command): Result
	{
		$state = $this->storage->load();
		$state->getHeader()->setSetupPath($command->setupPath);
		$this->storage->save($state);

		return new Result();
	}
}
