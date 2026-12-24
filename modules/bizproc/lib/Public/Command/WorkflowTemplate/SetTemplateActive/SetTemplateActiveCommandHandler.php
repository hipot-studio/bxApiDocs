<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\WorkflowTemplate\SetTemplateActive;

use Bitrix\Bizproc\Api\Data\WorkflowTemplateHistoryService\TemplateChangeAttribution;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeRequestSource;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\TemplateActivationOutcome;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\TemplateActivationWriter;
use Bitrix\Main\DI\ServiceLocator;

class SetTemplateActiveCommandHandler
{
	private readonly TemplateActivationWriter $writer;

	public function __construct()
	{
		$this->writer = ServiceLocator::getInstance()->get(TemplateActivationWriter::class);
	}

	public function __invoke(SetTemplateActiveCommand $command): TemplateActivationOutcome
	{
		return $this->writer->write(
			$command->templateId,
			$command->isActive,
			TemplateChangeAttribution::forUser($command->userId, TemplateChangeRequestSource::Editor),
		);
	}
}
