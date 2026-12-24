<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowTemplate;

use Bitrix\Bizproc\Api\Enum\Template\TemplateActivationBlock;
use Bitrix\Main\Error;

/**
 * What a write of ACTIVE did: whether it switched the template, the activity of the template after it, why an
 * activation was left undone and why a deactivation was refused.
 */
final readonly class TemplateActivationOutcome
{
	public function __construct(
		public bool $changed,
		public bool $isActive,
		public ?TemplateActivationBlock $block = null,
		public ?Error $error = null,
	)
	{
	}
}
