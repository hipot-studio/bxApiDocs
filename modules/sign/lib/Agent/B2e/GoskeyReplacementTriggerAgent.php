<?php

namespace Bitrix\Sign\Agent\B2e;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Sign\Service\B2e\GoskeyReplacement\PassService;

/**
 * Hourly entry that only asks {@see PassService::launch()}
 * whether a replacement stepper should be bound.
 */
final class GoskeyReplacementTriggerAgent
{
	public static function run(): string
	{
		/** @var PassService $passService */
		$passService = ServiceLocator::getInstance()->get(PassService::class);
		$passService->launch();

		return self::class . '::run();';
	}
}
