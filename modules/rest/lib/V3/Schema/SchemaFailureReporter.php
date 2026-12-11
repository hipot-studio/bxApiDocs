<?php

namespace Bitrix\Rest\V3\Schema;

use Bitrix\Main\Application;

final class SchemaFailureReporter
{
	public function report(string $moduleId, string $stage, ?string $sourceClass, \Throwable $cause): void
	{
		try
		{
			Application::getInstance()->getExceptionHandler()->writeToLog(
				new SchemaIsolationException($moduleId, $stage, $sourceClass, $cause),
			);
		}
		catch (\Throwable)
		{
			// a failed log write must not break the schema build it reports on
		}
	}
}
