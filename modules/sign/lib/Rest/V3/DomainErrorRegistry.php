<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3;

use Bitrix\Main;
use Bitrix\Sign\Rest\V3\Exception\SignRestException;

/**
 * Codes of domain errors a feature answers through REST v3 with its own refusal.
 */
interface DomainErrorRegistry
{
	/**
	 * @return SignRestException|null null when the error is not the registry's
	 */
	public function map(Main\Error $error): ?SignRestException;
}
