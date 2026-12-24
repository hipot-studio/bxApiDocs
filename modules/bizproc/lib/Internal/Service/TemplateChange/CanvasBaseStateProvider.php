<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateChange;

use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\PilotVersionRepository;
use Bitrix\Bizproc\Workflow\Template\AgentOwnedMetadata;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateDraftTable;

final class CanvasBaseStateProvider
{
	private const LIVE_STATE_FIELDS = [
		'TEMPLATE',
		'NAME',
		'DESCRIPTION',
		'PARAMETERS',
		'VARIABLES',
		'CONSTANTS',
	];
	private const PILOT_FIELDS = ['TEMPLATE', 'PARAMETERS', 'VARIABLES', 'CONSTANTS'];

	public function __construct(
		private readonly PilotVersionRepository $pilotRepository = new PilotVersionRepository(),
	)
	{
	}

	public function get(int $templateId): array
	{
		return $this->getFromDraftSnapshot(
			$templateId,
			WorkflowTemplateDraftTable::getLatestDraftWithDataByTemplateId($templateId),
		);
	}

	public function getFromDraftSnapshot(int $templateId, ?array $draft): array
	{
		if ($draft !== null)
		{
			return is_array($draft['TEMPLATE_DATA'])
				? AgentOwnedMetadata::stripFrom($draft['TEMPLATE_DATA'])
				: []
			;
		}

		$live = WorkflowTemplateTable::query()
			->setSelect(self::LIVE_STATE_FIELDS)
			->where('ID', $templateId)
			->setLimit(1)
			->fetch()
		;
		if (!$live)
		{
			return [];
		}

		// Only the scheme of the pilot is needed: the whole editor state would read the common revision once more.
		$pilotFields = $this->pilotRepository->getByTemplateId($templateId)?->executableFields;

		return $pilotFields === null
			? $live
			: array_merge($live, array_intersect_key($pilotFields, array_flip(self::PILOT_FIELDS)))
		;
	}
}
