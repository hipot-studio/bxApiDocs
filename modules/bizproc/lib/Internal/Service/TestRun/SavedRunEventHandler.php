<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TestRun;

use Bitrix\Bizproc\Internal\Model\TestRun\TestRunSavedTable;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Event;

class SavedRunEventHandler
{
	private const LOGGER_ID = 'bizproc.test_run';

	public static function onAfterWorkflowTemplateDelete(Event $event): void
	{
		$templateId = (int)$event->getParameter('ID');
		if ($templateId <= 0)
		{
			return;
		}

		try
		{
			TestRunSavedTable::deleteByFilter(['=TEMPLATE_ID' => $templateId]);
		}
		catch (\Throwable $exception)
		{
			(new LoggerFactory(alwaysReturnLogger: false))->createById(self::LOGGER_ID)?->warning(
				'Bizproc test run saved sets deletion failed for template {templateId}: {message}',
				[
					'templateId' => $templateId,
					'message' => $exception->getMessage(),
				],
			);
		}
	}
}
