<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Command\RequisitePreset;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\RequisitePreset\PresetService;
use Bitrix\Main;

final class SetDefaultCommand
{
	public function __construct(
		private readonly int $userId,
		private readonly int $id,
		private readonly string $ownerType,
		private readonly ?PresetService $service = null,
	)
	{
	}

	public function run(): Main\Result
	{
		$result = new Main\Result();
		if ($this->userId <= 0 || $this->userId !== (int)Container::getInstance()->getContext()->getUserId()
			|| !Container::getInstance()->getUserPermissions($this->userId)->isCrmAdmin())
		{
			return $result->addError(new Main\Error('', 'ACCESS_DENIED'));
		}
		try
		{
			return ($this->service ?? new PresetService())->setDefault($this->id, $this->ownerType);
		}
		catch (\Throwable)
		{
			return $result->addError(new Main\Error('', 'PRESET_OPERATION_FAILED'));
		}
	}
}
