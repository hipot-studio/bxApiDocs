<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Stepper;

use Bitrix\Bizproc\Public\Service\TemplateDigest\TemplateDigestFillService;
use Bitrix\Main\Update\Stepper;

/**
 * Derives the digests of the templates of nodes stored before the digests existed, and rewrites them all after
 * a switch-on of the rollback flag or a change of the parser version.
 *
 * The step is done by {@see TemplateDigestFillService}; the stepper only keeps the cursor over the template ids.
 */
final class TemplateDigestFillStepper extends Stepper
{
	protected static $moduleId = 'bizproc';

	public function execute(array &$option): bool
	{
		$option['lastId'] = (int)($option['lastId'] ?? 0);
		$option['steps'] = (int)($option['steps'] ?? 0);

		$result = (new TemplateDigestFillService())->fillStep($option['lastId']);
		if ($result->finished)
		{
			return self::FINISH_EXECUTION;
		}

		$option['lastId'] = $result->lastTemplateId;
		$option['steps'] += $result->processedCount;

		return self::CONTINUE_EXECUTION;
	}
}
