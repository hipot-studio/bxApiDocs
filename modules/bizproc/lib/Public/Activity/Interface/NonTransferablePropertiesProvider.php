<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Interface;

/**
 * Activity whose properties are bound to the template they were set in: a copy, an export file and an import
 * get the node without them.
 */
interface NonTransferablePropertiesProvider
{
	/** @return array<int, string> */
	public static function getNonTransferableProperties(): array;
}
