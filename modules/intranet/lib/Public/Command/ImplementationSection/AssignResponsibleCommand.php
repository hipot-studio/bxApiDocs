<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\ImplementationSection;

use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;
use Bitrix\Main\Validation\Rule\PositiveNumber;

class AssignResponsibleCommand extends AbstractCommand
{
	public function __construct(
		#[PositiveNumber]
		public readonly int $userId,
		public readonly string $moduleId,
		public readonly string $sectionCode,
		#[PositiveNumber]
		public readonly int $responsibleId,
	)
	{
	}

	protected function execute(): Result
	{
		return (new AssignResponsibleHandler())($this);
	}
}
