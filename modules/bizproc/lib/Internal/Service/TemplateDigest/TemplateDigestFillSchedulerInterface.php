<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateDigest;

interface TemplateDigestFillSchedulerInterface
{
	/**
	 * Starts the fill of the template digests over: drops the cursor of an unfinished pass and schedules
	 * a new pass.
	 *
	 * @return void
	 */
	public function restart(): void;
}
