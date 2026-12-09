<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Trigger;

use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\PilotVersionRepository;
use Bitrix\Bizproc\Starter\Dto\TriggerUpgradeDto;
use Bitrix\Bizproc\Workflow\Template\Converter\NodesToTemplate;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTriggerTable;
use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Json;

final class ApplyRulesRepairService
{
	private array $historicalCandidates = [];

	public static function createRecoveryError(
		string $reason = '',
		string $code = 'APPLY_RULES_RECOVERY_FAILED',
	): Error
	{
		return new Error(
			Loc::getMessage('BIZPROC_APPLY_RULES_RECOVERY_FAILED'),
			$code,
			$reason !== '' ? ['reason' => $reason] : null,
		);
	}

	public function needsRepair(int $templateId, string $triggerName, string $triggerType,
		?string $stored, array $complexType): bool
	{
		$rules = $this->decodeRules($stored);
		if ($rules !== [])
		{
			return $rules === null;
		}
		$key = serialize([$templateId, $triggerName, $triggerType]);
		if (isset($this->historicalCandidates[$key]))
		{
			return true;
		}
		try
		{
			$owner = \CBPRuntime::getRuntime()->getDocumentService()->getStarterModuleSettings($complexType);
			$upgrade = $owner?->getTriggerUpgradeMap()[$triggerType] ?? null;
			if ($upgrade instanceof TriggerUpgradeDto && $upgrade->triggerType !== '')
			{
				$this->historicalCandidates[$key] = ['complexType' => $complexType, 'owner' => get_class($owner)];
				return true;
			}
		}
		catch (\Throwable)
		{
		}

		return false;
	}

	public function repair(int $templateId, string $triggerName, string $triggerType): Result
	{
		return $this->repairRow($templateId, $triggerName, $triggerType);
	}

	public function repairBatch(int $templateId, array $rows): void
	{
		$candidates = [];
		foreach ($rows as $row)
		{
			if ($this->needsRepair($templateId, $row['TRIGGER_NAME'], $row['TRIGGER_TYPE'],
				$row['STORED_APPLY_RULES'], [$row['MODULE_ID'], $row['ENTITY'], $row['DOCUMENT_TYPE']]))
			{
				$candidates[] = $row;
			}
		}
		if ($candidates === [])
		{
			return;
		}
		$connection = Application::getConnection();
		$transactionStarted = false;
		try
		{
			$connection->startTransaction();
			$transactionStarted = true;
			$template = $this->readLockedTemplate($templateId);
			foreach ($candidates as $row)
			{
				$this->repairRow($templateId, $row['TRIGGER_NAME'], $row['TRIGGER_TYPE'], $template);
			}
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			if ($transactionStarted)
			{
				try
				{
					$connection->rollbackTransaction();
				}
				catch (\Throwable $rollbackException)
				{
					Application::getInstance()->getExceptionHandler()->writeToLog($rollbackException);
				}
			}
		}
		finally
		{
			foreach ($candidates as $row)
			{
				unset($this->historicalCandidates[serialize([$templateId, $row['TRIGGER_NAME'], $row['TRIGGER_TYPE']])]);
			}
		}
	}

	private function readLockedTemplate(int $templateId): array
	{
		if (!(new PilotVersionRepository())->lockTemplateForUpdate($templateId))
		{
			throw new \RuntimeException('Published template is missing.');
		}
		$template = WorkflowTemplateTable::query()
			->setSelect(['ACTIVE', 'TEMPLATE', 'PARAMETERS'])
			->where('ID', $templateId)->fetch();
		if (!$template || $template['ACTIVE'] !== 'Y')
		{
			throw new \RuntimeException('Published template is unavailable.');
		}

		return $template;
	}

	private function repairRow(int $templateId, string $triggerName, string $triggerType,
		?array $template = null): Result
	{
		$connection = Application::getConnection();
		$transactionStarted = false;
		try
		{
			$connection->startTransaction();
			$transactionStarted = true;
			$template ??= $this->readLockedTemplate($templateId);
			$row = $this->readRow($templateId, $triggerName);
			if (!$template || $template['ACTIVE'] !== 'Y' || !$row || $row['TRIGGER_TYPE'] !== $triggerType)
			{
				throw new \RuntimeException('Published trigger is unavailable.');
			}
			$rules = $this->decodeRules($row['STORED_APPLY_RULES']);
			$complexType = [$row['MODULE_ID'], $row['ENTITY'], $row['DOCUMENT_TYPE']];
			$historical = $rules === [] && $this->needsRepair(
				$templateId, $triggerName, $triggerType, $row['STORED_APPLY_RULES'], $complexType,
			);
			if ($historical)
			{
				$key = serialize([$templateId, $triggerName, $triggerType]);
				$witness = $this->historicalCandidates[$key];
				$owner = \CBPRuntime::getRuntime()->getDocumentService()->getStarterModuleSettings($complexType);
				$upgrade = $owner?->getTriggerUpgradeMap()[$triggerType] ?? null;
				if ($complexType !== $witness['complexType']
					|| !$owner || get_class($owner) !== $witness['owner']
					|| !($upgrade instanceof TriggerUpgradeDto) || $upgrade->triggerType === '')
				{
					throw new \RuntimeException('Historical trigger owner cannot be confirmed.');
				}
			}
			if ($rules === null || $historical)
			{
				$graph = $template['TEMPLATE'];
				if (($graph[0]['Type'] ?? null) !== NodesToTemplate::ROOT_NODE_TYPE)
				{
					throw new \RuntimeException('Published graph is unavailable.');
				}
				$nodes = array_values(array_filter($graph[0]['Children'] ?? [],
					static fn(array $node): bool => ($node['Name'] ?? null) === $triggerName
						&& ($node['Type'] ?? null) === $triggerType && ($node['Activated'] ?? 'Y') === 'Y'));
				if (count($nodes) !== 1)
				{
					throw new \RuntimeException('Exact published trigger is unavailable.');
				}
				$properties = $nodes[0]['Properties'] ?? [];
				if ($historical && ($properties['Document'] ?? null) !== implode('@', $complexType))
				{
					throw new \RuntimeException('Published trigger document context differs.');
				}
				if ($triggerType === 'CrmEntityFieldChangedTrigger' && !empty($properties['Rules'])
					&& (!is_array($properties['NodeCondition'] ?? null) || $properties['NodeCondition'] === []))
				{
					throw new \RuntimeException('Published trigger has no verifiable materialized condition.');
				}
				$triggers = WorkflowTemplateTriggerTable::filterTriggersByActivities($nodes);
				$rules = $triggers[0]['APPLY_RULES'] ?? null;
				if (!is_array($rules) || $rules === [])
				{
					throw new \RuntimeException('Published trigger cannot build verifiable rules.');
				}
				$expected = Json::decode(WorkflowTemplateTriggerTable::encodeApplyRules($triggerName, $rules));
				$updated = WorkflowTemplateTriggerTable::update(
					['TEMPLATE_ID' => $templateId, 'TRIGGER_NAME' => $triggerName], ['APPLY_RULES' => $rules],
				);
				if (!$updated->isSuccess())
				{
					throw new \RuntimeException('Apply rules update failed.');
				}
				$row = $this->readRow($templateId, $triggerName);
				$readback = $row ? $this->decodeRules($row['STORED_APPLY_RULES']) : null;
				if ($readback !== $expected)
				{
					throw new \RuntimeException('Apply rules readback failed.');
				}
				$rules = $readback;
			}
			$connection->commitTransaction();
			return (new Result())->setData(['rules' => $rules]);
		}
		catch (\Throwable $exception)
		{
			if ($transactionStarted)
			{
				try
				{
					$connection->rollbackTransaction();
				}
				catch (\Throwable $rollbackException)
				{
					Application::getInstance()->getExceptionHandler()->writeToLog($rollbackException);
				}
			}
			$code = 'APPLY_RULES_RECOVERY_FAILED';
			if ($exception instanceof \CBPWorkflowTemplateValidationException)
			{
				foreach ($exception->getErrors() as $error)
				{
					if (($error['code'] ?? null) === 'APPLY_RULES_TOO_LARGE')
					{
						$code = 'APPLY_RULES_TOO_LARGE';
					}
				}
			}
			return (new Result())->addError(self::createRecoveryError('', $code));
		}
		finally
		{
			unset($this->historicalCandidates[serialize([$templateId, $triggerName, $triggerType])]);
		}
	}

	private function readRow(int $templateId, string $triggerName): array|false
	{
		return WorkflowTemplateTriggerTable::query()
			->registerRuntimeField(new ExpressionField('STORED_APPLY_RULES', '%s', 'APPLY_RULES'))
			->setSelect(['TRIGGER_TYPE', 'STORED_APPLY_RULES', 'MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE'])
			->where('TEMPLATE_ID', $templateId)->where('TRIGGER_NAME', $triggerName)->fetch();
	}

	private function decodeRules(?string $stored): ?array
	{
		if ($stored === null || $stored === '')
		{
			return null;
		}
		try
		{
			$rules = Json::decode($stored);
			return is_array($rules) ? $rules : null;
		}
		catch (\Throwable)
		{
			return null;
		}
	}
}
