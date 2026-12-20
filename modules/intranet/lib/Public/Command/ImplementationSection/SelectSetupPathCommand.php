<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\ImplementationSection;

use Bitrix\Intranet\Internal\Entity\ImplementationSection\SetupPath;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;
use Bitrix\Main\Validation\Rule\PositiveNumber;

class SelectSetupPathCommand extends AbstractCommand
{
	public function __construct(
		#[PositiveNumber]
		public readonly int $userId,
		public readonly SetupPath $setupPath,
	)
	{
	}

	protected function execute(): Result
	{
		return (new SelectSetupPathHandler())($this);
	}
}
