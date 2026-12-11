<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Exception\Tracking;

use RuntimeException;

/**
 * The tariff of the portal does not include the call tracking, so the values of the pool are not distributed among
 * the sources; nothing is written.
 *
 * @internal
 */
final class TrackingCallTariffException extends RuntimeException
{
	public function __construct()
	{
		parent::__construct('The tariff of the portal does not include the call tracking.');
	}
}
