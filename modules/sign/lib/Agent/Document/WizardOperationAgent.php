<?php

namespace Bitrix\Sign\Agent\Document;

use Bitrix\Sign\Service\Container;

final class WizardOperationAgent
{
	public static function getName(): string
	{
		return self::class . '::run();';
	}

	public static function run(): string
	{
		try
		{
			Container::instance()->getWizardOperationService()->drainQueue();
		}
		catch (\Throwable $exception)
		{
			Container::instance()->getLogger('Agent')->error(
				'WizardOperationAgent: {message}',
				['message' => $exception->getMessage()],
			);
		}

		return self::getName();
	}
}
