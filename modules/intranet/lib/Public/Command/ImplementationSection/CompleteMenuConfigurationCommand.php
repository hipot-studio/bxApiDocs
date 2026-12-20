<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\ImplementationSection;

use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;
use Bitrix\Main\Validation\Rule\PositiveNumber;

class CompleteMenuConfigurationCommand extends AbstractCommand
{
	public function __construct(#[PositiveNumber] public readonly int $userId)
	{
	}

	protected function execute(): Result
	{
		return (new CompleteMenuConfigurationHandler())($this);
	}
}
