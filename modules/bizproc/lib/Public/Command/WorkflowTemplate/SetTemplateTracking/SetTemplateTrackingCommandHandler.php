<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\WorkflowTemplate\SetTemplateTracking;

use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\TemplateTrackingService;

class SetTemplateTrackingCommandHandler
{
	private readonly TemplateTrackingService $service;

	public function __construct()
	{
		$this->service = new TemplateTrackingService();
	}

	/**
	 * @return int|null unix time the journaling of the template ends at
	 */
	public function __invoke(SetTemplateTrackingCommand $command): ?int
	{
		if (!$this->service->isRestricted())
		{
			return null;
		}

		if ($command->isEnabled)
		{
			$this->service->enable($command->templateId);
		}
		else
		{
			$this->service->disable($command->templateId);
		}

		return $this->service->getActiveTill($command->templateId);
	}
}
