<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider\WorkflowTemplate;

use Bitrix\Bizproc\Api\Enum\Template\TemplateActivationBlock;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\TemplateActivationGuard;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Whether a template is put to work (ACTIVE) and what keeps its activity out of the hands of the editor.
 */
final class TemplateActivityProvider
{
	public function isActive(int $templateId): bool
	{
		if ($templateId <= 0)
		{
			return false;
		}

		$row = WorkflowTemplateTable::query()
			->setSelect(['ACTIVE'])
			->where('ID', $templateId)
			->setLimit(1)
			->fetch()
		;

		return is_array($row) && $row['ACTIVE'] === 'Y';
	}

	public function getActivationBlock(int $templateId): ?TemplateActivationBlock
	{
		return $this->getGuard()->getActivationBlock($templateId);
	}

	public function isActivityManaged(int $templateId): bool
	{
		return $this->getGuard()->isActivityManaged($templateId);
	}

	private function getGuard(): TemplateActivationGuard
	{
		return ServiceLocator::getInstance()->get(TemplateActivationGuard::class);
	}
}
