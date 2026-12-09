<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider\WorkflowTemplate;

use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\TemplateTrackingService;

final class TemplateTrackingProvider
{
	public function __construct(
		private readonly TemplateTrackingService $service = new TemplateTrackingService(),
	)
	{
	}

	public function isRestricted(): bool
	{
		return $this->service->isRestricted();
	}

	/**
	 * @return int|null unix time the journaling of the template ends at
	 */
	public function getActiveTill(int $templateId): ?int
	{
		if (!$this->service->isRestricted())
		{
			return null;
		}

		return $this->service->getActiveTill($templateId);
	}
}
