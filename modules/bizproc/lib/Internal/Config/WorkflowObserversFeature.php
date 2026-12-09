<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Config;

use Bitrix\Bizproc\Public\Feature\WorkflowObserver\WorkflowObserversFlag;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\Context;

/**
 * The only place the module reads the flag of the workflow observers API.
 *
 * @internal
 */
final class WorkflowObserversFeature
{
	/**
	 * The flag is evaluated for the portal: an empty context keeps rules bound to the current user out of it.
	 */
	public static function isEnabled(): bool
	{
		return Feature::isEnabled(WorkflowObserversFlag::class, new Context());
	}
}
