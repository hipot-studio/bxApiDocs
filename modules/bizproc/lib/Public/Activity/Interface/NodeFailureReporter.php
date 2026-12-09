<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Interface;

use Bitrix\Main\Error;

/**
 * A node that reports a controlled failure: the engine gives it the ErrorMessage property and clears it before
 * every execution, the editor gets the field of it. The usual implementation is
 * {@see \Bitrix\Bizproc\Public\Activity\Mixins\NodeFailureReporting}.
 */
interface NodeFailureReporter
{
	public function fail(Error $error): void;
}
