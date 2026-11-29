<?php

declare(strict_types=1);

namespace Bitrix\Disk\Public\Command\Vibeoffice;

use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Result;
use Bitrix\Main\Validation\ValidationResult;

final class DisableCloudAutoConnectCommand extends AbstractCommand
{
	protected function validate(): ValidationResult
	{
		return new ValidationResult();
	}

	protected function execute(): Result
	{
		return ServiceLocator::getInstance()->get(DisableCloudAutoConnectCommandHandler::class)($this);
	}
}
