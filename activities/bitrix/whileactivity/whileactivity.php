<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Internal\Service\WorkflowState\IterationBudgetHolder;
use Bitrix\Bizproc\Public\Activity\Interface\HistorySettingTitlesProvider;
use Bitrix\Main\Localization\Loc;

class CBPWhileActivity extends CBPCompositeActivity implements IBPActivityEventListener, HistorySettingTitlesProvider
{
	/** The one condition kind an AI agent composes for a loop; every other installed kind is carried verbatim. */
	public const AI_AUTHORABLE_CONDITION = 'fieldcondition';

	private const CYCLE_LIMIT = 1000;
	private int $cycleCounter = 0;
	private int $rootCycleCounter = 0;

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = ["Title" => "", "Condition" => null];
	}

	public static function getHistorySettingTitles(): array
	{
		Loc::loadMessages(__DIR__ . '/properties_dialog.php');

		return [
			'Condition' => Loc::getMessage('BPWA_PD_TYPE') ?? '',
		];
	}

	public function pullProperties(): array
	{
		$condition = $this->Condition;
		$this->Condition = null;

		$result = parent::pullProperties();
		$this->Condition = $condition;

		return $result;
	}

	protected function GetACNames()
	{
		$ar = parent::GetACNames();
		if ($this->arProperties["Condition"] != null)
		{
			$ar[] = mb_substr(get_class($this->arProperties["Condition"]), 3);
		}

		return $ar;
	}

	public function initializeFromArray($arParams)
	{
		if (is_array($arParams))
		{
			foreach ($arParams as $key => $value)
			{
				$this->arProperties["Condition"] = $this->CreateCondition($key, $value);
				if ($this->arProperties["Condition"] != null)
				{
					break;
				}
			}

			$this->arProperties['Title'] = $arParams['Title'] ?? '';
		}
	}

	private function CreateCondition($conditionCode, $data)
	{
		$runtime = CBPRuntime::GetRuntime();
		if ($runtime->IncludeActivityFile($conditionCode))
		{
			return CBPActivityCondition::CreateInstance($conditionCode, $data);
		}
		else
		{
			return null;
		}
	}

	public function execute()
	{
		if (!$this->hasIterations())
		{
			$this->outputPortId = 1;
			$this->trackError(GetMessage('BPWA_ERROR_EMPTY_BODY'));

			return CBPActivityExecutionStatus::Closed;
		}

		if ($this->tryNextIteration())
		{
			return CBPActivityExecutionStatus::Executing;
		}

		return CBPActivityExecutionStatus::Closed;
	}

	public function cancel()
	{
		$activity = $this->arActivities[0] ?? null;
		if ($activity && $activity->executionStatus === CBPActivityExecutionStatus::Executing)
		{
			$this->workflow->cancelActivity($activity);

			return CBPActivityExecutionStatus::Canceling;
		}

		return CBPActivityExecutionStatus::Closed;
	}

	public function onEvent(CBPActivity $sender, $arEventParameters = [])
	{
		$sender->RemoveStatusChangeHandler(self::ClosedEvent, $this);

		if (!$this->tryNextIteration())
		{
			$this->workflow->CloseActivity($this);
		}
	}

	public function __wakeup()
	{
		$this->cycleCounter = 0;
	}

	private function tryNextIteration()
	{
		$this->outputPortId = 1;

		if (
			$this->executionStatus === CBPActivityExecutionStatus::Canceling
			|| $this->executionStatus === CBPActivityExecutionStatus::Faulting
		)
		{
			return false;
		}

		if (!($this->Condition instanceof CBPActivityCondition))
		{
			return false;
		}

		if (!$this->checkIterationsLimit())
		{
			return false;
		}

		if (!$this->Condition->Evaluate($this))
		{
			return false;
		}

		$this->incrementRootIterationsCounter();

		if (count($this->arActivities) > 0)
		{
			/** @var CBPActivity $activity */
			$activity = $this->arActivities[0];
			$activity->ReInitialize();
			$activity->AddStatusChangeHandler(self::ClosedEvent, $this);
			$this->workflow->ExecuteActivity($activity);

			return true;
		}

		$this->outputPortId = 0;

		return false;
	}

	public static function getAiPassthroughSettingNames(array $documentType): array
	{
		// The condition is stored under a property key equal to the condition code; take the codes from the
		// same source as the graph.
		return \Bitrix\Bizproc\Integration\AiAssistant\ConditionSettingNames::all($documentType);
	}

	/**
	 * A loop restricts every condition kind but {@see self::AI_AUTHORABLE_CONDITION}, which is stricter than the
	 * branch: there an unauthorable kind is only the executable one, here it is everything the agent does not
	 * compose. The loop has no "otherwise" state to fall back on - an empty condition means the body never runs -
	 * so a kind the agent cannot compose has to arrive from the published version or not at all.
	 */
	public static function getAiRestrictedSettingNames(array $documentType): array
	{
		return array_values(array_diff(
			\Bitrix\Bizproc\Integration\AiAssistant\ConditionSettingNames::all($documentType),
			[self::AI_AUTHORABLE_CONDITION],
		));
	}

	public static function GetPropertiesDialog(
		$documentType,
		$activityName,
		$arWorkflowTemplate,
		$arWorkflowParameters,
		$arWorkflowVariables,
		$arCurrentValues = null,
		$formName = "",
		$popupWindow = null,
		$currentSiteId = null,
		$arWorkflowConstants = null,
	)
	{
		if (!is_array($arWorkflowParameters))
		{
			$arWorkflowParameters = [];
		}
		if (!is_array($arWorkflowVariables))
		{
			$arWorkflowVariables = [];
		}

		$runtime = CBPRuntime::GetRuntime();
		$arActivities = $runtime->SearchActivitiesByType("condition", $documentType);

		$defaultCondition = "";
		$defaultConditionValue = null;
		if (!is_array($arCurrentValues))
		{
			$arCurrentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
			if (is_array($arCurrentActivity["Properties"]))
			{
				foreach ($arCurrentActivity["Properties"] as $key => $value)
				{
					if (array_key_exists($key, $arActivities))
					{
						$defaultCondition = $key;
						$defaultConditionValue = $value;
						break;
					}
				}
			}
		}

		$firstConditionType = "";
		$arActivityKeys = array_keys($arActivities);
		foreach ($arActivityKeys as $activityKey)
		{
			if (!empty($arActivities[$activityKey]['EXCLUDED']))
			{
				unset($arActivities[$activityKey]);
				continue;
			}
			$runtime->IncludeActivityFile($activityKey);
			$v = CBPActivityCondition::CallStaticMethod(
				$activityKey,
				"GetPropertiesDialog",
				[
					$documentType,
					$arWorkflowTemplate,
					$arWorkflowParameters,
					$arWorkflowVariables,
					(($defaultCondition == $activityKey) ? $defaultConditionValue : null),
					$arCurrentValues,
					$formName,
					$popupWindow,
					$currentSiteId,
					$arWorkflowConstants,
				]
			);
			if ($v == null)
			{
				unset($arActivities[$activityKey]);
				continue;
			}

			$arActivities[$activityKey]["PROPERTIES_DIALOG"] = $v;
			if ($firstConditionType == '')
			{
				$firstConditionType = $activityKey;
			}
		}

		if (!is_array($arCurrentValues))
		{
			$arCurrentValues = ["condition_type" => $defaultCondition];
		}

		return $runtime->ExecuteResourceFile(
			__FILE__,
			"properties_dialog.php",
			[
				"arActivities" => $arActivities,
				"arCurrentValues" => $arCurrentValues,
				"firstConditionType" => $firstConditionType,
			]
		);
	}

	public static function ValidateProperties($arTestProperties = [], CBPWorkflowTemplateUser $user = null)
	{
		$arErrors = [];

		$runtime = CBPRuntime::GetRuntime();
		$propertyCodes = is_array($arTestProperties) ? array_keys($arTestProperties) : [];
		$arActivities = $runtime->searchConditionActivities($propertyCodes);
		$conditionFound = false;

		foreach ($arTestProperties as $key => $value)
		{
			if (array_key_exists(mb_strtolower($key), $arActivities) && $runtime->IncludeActivityFile($key))
			{
				$arErrors = array_merge(
					CBPActivityCondition::CallStaticMethod(
						$key,
						"ValidateProperties",
						[$value, $user]
					),
					$arErrors
				);
				$conditionFound = true;
			}
		}

		if (!$conditionFound)
		{
			$arErrors[] = [
				"code" => "condition",
				"message" => GetMessage("BPWA_CONDITION_NOT_SET"),
			];
		}

		return array_merge($arErrors, parent::ValidateProperties($arTestProperties, $user));
	}

	public static function GetPropertiesDialogValues(
		$documentType,
		$activityName,
		&$arWorkflowTemplate,
		&$arWorkflowParameters,
		&$arWorkflowVariables,
		$arCurrentValues,
		&$arErrors,
		$arWorkflowConstants = null
	)
	{
		$runtime = CBPRuntime::GetRuntime();
		$arActivities = $runtime->SearchActivitiesByType("condition", $documentType);

		if (!array_key_exists($arCurrentValues["condition_type"], $arActivities))
		{
			$arErrors[] = [
				"code" => "",
				"message" => GetMessage("BPWA_INVALID_CONDITION_TYPE"),
			];
			return false;
		}

		$condition = CBPActivityCondition::CallStaticMethod(
			$arCurrentValues["condition_type"],
			"GetPropertiesDialogValues",
			[
				$documentType,
				$arWorkflowTemplate,
				$arWorkflowParameters,
				$arWorkflowVariables,
				$arCurrentValues,
				&$arErrors,
				$arWorkflowConstants,
			]
		);

		if ($condition != null)
		{
			$arCurrentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
			$arCurrentActivity["Properties"] = [];

			$arCurrentActivity["Properties"][$arCurrentValues["condition_type"]] = $condition;

			return true;
		}

		return false;
	}

	public function collectUsages()
	{
		$usages = parent::collectUsages();
		if ($this->Condition instanceof CBPActivityCondition)
		{
			$usages = array_merge($usages, $this->Condition->collectUsages($this));
		}
		return $usages;
	}

	/**
	 * @return void
	 * @throws Exception
	 */
	private function checkIterationsLimit(): bool
	{
		// local counter
		$this->cycleCounter++;
		if ($this->cycleCounter > self::CYCLE_LIMIT)
		{
			throw new \CBPInvalidOperationException(GetMessage("BPWA_CYCLE_LIMIT"));
		}

		$budgetHolder = $this->getRootActivity();
		if ($budgetHolder instanceof IterationBudgetHolder)
		{
			if ($budgetHolder->isIterationBudgetExhausted())
			{
				$this->trackError(
					GetMessage('BPWA_ROOT_CYCLE_LIMIT', ['#LIMIT#' => $budgetHolder->getIterationBudgetLimit()])
				);

				return false;
			}

			return true;
		}

		// root counter
		static $rootLimit;
		$rootLimit ??= \Bitrix\Main\Config\Option::get('bizproc', 'limit_while_iterations', 1000);

		if ($rootLimit > 0)
		{
			$rootWhile = $this->getRootWhileActivity();
			if ($rootWhile->rootCycleCounter > $rootLimit)
			{
				$msgCode = ($rootWhile === $this) ? 'BPWA_ROOT_CYCLE_LIMIT' : 'BPWA_PARENT_ROOT_CYCLE_LIMIT';
				$this->trackError(GetMessage($msgCode, ['#LIMIT#' => $rootLimit]));

				return false;
			}
		}

		return true;
	}

	private function incrementRootIterationsCounter(): void
	{
		$budgetHolder = $this->getRootActivity();
		if ($budgetHolder instanceof IterationBudgetHolder)
		{
			$budgetHolder->consumeIterationBudget();

			return;
		}

		$rootWhile = $this->getRootWhileActivity();
		$rootWhile->rootCycleCounter++;
	}

	private function getRootWhileActivity(): \CBPWhileActivity
	{
		$rootWhile = $this;
		$parent = $this;

		while ($parent->parent !== null)
		{
			$parent = $parent->parent;
			if ($parent instanceof \CBPWhileActivity)
			{
				$rootWhile = $parent;
			}
		}

		return $rootWhile;
	}

	private function hasIterations(): bool
	{
		if (!empty($this->arActivities))
		{
			return true;
		}

		$rootActivity = $this->getRootActivity();
		if ($rootActivity instanceof CBPNodeWorkflowActivity)
		{
			$names = $rootActivity->getOutputNames($this->getName());

			return !empty($names);
		}

		return false;
	}
}
