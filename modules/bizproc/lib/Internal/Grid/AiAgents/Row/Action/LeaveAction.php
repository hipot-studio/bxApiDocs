<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Grid\AiAgents\Row\Action;

use Bitrix\Bizproc\Internal\AiAgent\Access\Dto\AccessState;
use Bitrix\Bizproc\Internal\Grid\AiAgents\AiAgentsActionType;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

class LeaveAction extends JsGridAction
{
	public static function getId(): string
	{
		return AiAgentsActionType::LEAVE_AGENT->value;
	}

	public function processRequest(HttpRequest $request): ?Result
	{
		return null;
	}

	protected function getText(): string
	{
		return Loc::getMessage('BIZPROC_AI_AGENTS_GRID_ACTION_LEAVE') ?? '';
	}

	public function getControl(array $rawFields): ?array
	{
		if (!$this->isEnabled($rawFields))
		{
			return null;
		}

		$control = parent::getControl($rawFields);
		if (isset($control))
		{
			$control['attrs'] = ['data-test-id' => 'bizproc-ai-agents-grid-action-leave'];
		}

		return $control;
	}

	protected function isEnabled(array $rawFields): bool
	{
		return $this->getTemplateId($rawFields) > 0
			&& ($rawFields['ACCESS_STATE'] ?? null) === AccessState::Joined->value
		;
	}

	protected function getActionParams(array $rawFields): array
	{
		return ['templateId' => $this->getTemplateId($rawFields)];
	}

	private function getTemplateId(array $rawFields): int
	{
		return (int)filter_var($rawFields['ID'] ?? '', FILTER_VALIDATE_INT, [
			'options' => ['min_range' => 1],
		]);
	}
}
