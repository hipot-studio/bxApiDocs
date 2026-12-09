<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Stepper;

use Bitrix\Bizproc\Internal\Service\TemplateDigest\TemplateDigestFillSchedulerInterface;
use Bitrix\Main\Config\Option;

final class TemplateDigestFillStepperScheduler implements TemplateDigestFillSchedulerInterface
{
	// The stepper walks the templates in batches, and a zero delay would run the first batch inside the
	// request that scheduled the fill.
	private const FILL_DELAY = 60;

	public function restart(): void
	{
		Option::delete(
			'main.stepper.' . TemplateDigestFillStepper::getModuleId(),
			['name' => TemplateDigestFillStepper::class],
		);
		TemplateDigestFillStepper::bind(self::FILL_DELAY);
	}
}
