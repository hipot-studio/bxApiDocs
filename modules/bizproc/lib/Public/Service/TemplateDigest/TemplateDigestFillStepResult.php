<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TemplateDigest;

/**
 * Outcome of {@see TemplateDigestFillService::fillStep()}.
 *
 * A finished step did no work and keeps the cursor it was given. The processed count includes the templates
 * whose rewrite failed: the cursor moves past them as well.
 */
final class TemplateDigestFillStepResult
{
	public function __construct(
		public readonly bool $finished,
		public readonly int $lastTemplateId,
		public readonly int $processedCount,
	)
	{
	}
}
