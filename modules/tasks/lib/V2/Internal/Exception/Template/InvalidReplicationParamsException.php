<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Exception\Template;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use RuntimeException;

class InvalidReplicationParamsException extends RuntimeException
{
	public const ERROR_CODE = 'TASKS_TEMPLATE_REPLICATION_PARAMS_INVALID';

	public function __construct()
	{
		parent::__construct(Loc::getMessage(self::ERROR_CODE));
	}

	public function toError(): Error
	{
		return new Error($this->getMessage(), self::ERROR_CODE);
	}
}
