<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowTemplate;

use Bitrix\Bizproc\Api\Enum\Template\TemplateActivationBlock;
use Bitrix\Bizproc\Internal\Entity\AiAgent\ManagedAgentInstanceState;
use Bitrix\Bizproc\Internal\Model\AiAgent\ManagedAgentInstanceTable;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\AiAgentRepository;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Guards the switch of ACTIVE of the copies of AI agents, whose activity belongs to their own flows: the
 * confirmation of a launch and the lifecycle of a managed system agent. Each check is one read by an index.
 */
class TemplateActivationGuard
{
	public function getActivationBlock(int $templateId): ?TemplateActivationBlock
	{
		if ($templateId <= 0)
		{
			return null;
		}

		if (ServiceLocator::getInstance()->get(AiAgentRepository::class)->findLaunchPending($templateId) !== null)
		{
			return TemplateActivationBlock::LaunchPending;
		}

		$state = $this->findInstanceState($templateId);
		if ($state !== null && $state !== ManagedAgentInstanceState::Enabled->value)
		{
			return TemplateActivationBlock::ManagedSystemAgent;
		}

		return null;
	}

	/**
	 * The template is a copy of a managed system AI agent, in any state of its lifecycle.
	 */
	public function isActivityManaged(int $templateId): bool
	{
		return $templateId > 0 && $this->findInstanceState($templateId) !== null;
	}

	private function findInstanceState(int $templateId): ?string
	{
		$row = ManagedAgentInstanceTable::query()
			->setSelect(['STATE'])
			->where('TEMPLATE_ID', $templateId)
			->setLimit(1)
			->fetch()
		;

		return is_array($row) ? (string)$row['STATE'] : null;
	}
}
