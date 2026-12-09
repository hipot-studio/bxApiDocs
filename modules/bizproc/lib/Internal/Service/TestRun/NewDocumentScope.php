<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TestRun;

/**
 * The time a test run creates its new document: the automation the module starts on the creation is suppressed
 * ({@see \Bitrix\Bizproc\Starter\Starter::start()}), since the id of the document is not yet known to the run.
 */
final class NewDocumentScope
{
	private static bool $isOpen = false;

	public static function run(\Closure $create): mixed
	{
		self::$isOpen = true;

		try
		{
			return $create();
		}
		finally
		{
			self::$isOpen = false;
		}
	}

	public static function isOpen(): bool
	{
		return self::$isOpen;
	}
}
