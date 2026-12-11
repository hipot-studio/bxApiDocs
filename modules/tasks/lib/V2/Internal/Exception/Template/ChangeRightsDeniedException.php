<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Exception\Template;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use RuntimeException;

/**
 * Refusal to change the access list of a template. It is told apart from the tariff refusal:
 * there the feature is off for everybody, here the user is not the one who hands out access.
 */
class ChangeRightsDeniedException extends RuntimeException
{
	public const ERROR_CODE = 'TASKS_TEMPLATE_CHANGE_RIGHTS_DENIED';

	public function __construct()
	{
		parent::__construct(Loc::getMessage(self::ERROR_CODE));
	}

	public function toError(): Error
	{
		return new Error($this->getMessage(), self::ERROR_CODE);
	}
}
