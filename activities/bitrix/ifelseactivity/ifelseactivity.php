<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

/** @property-read ?array Conditions */
class CBPIfElseActivity extends CBPCompositeActivity
{
	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = [
			'Title' => '',
			'Conditions' => null,
		];
	}

	public function execute()
	{
		$nodeStatus = $this->executeLikeNode();
		if ($nodeStatus)
		{
			return $nodeStatus;
		}

		$flag = true;
		foreach ($this->arActivities as $activity)
		{
			if (
				$activity->isActivated()
				&& (($activity->Condition == null) || $activity->Condition->Evaluate($activity))
			)
			{
				$flag = false;
				$activity->AddStatusChangeHandler(self::ClosedEvent, $this);
				$this->workflow->ExecuteActivity($activity);
				break;
			}
		}
		if (!$flag)
		{
			return CBPActivityExecutionStatus::Executing;
		}

		return CBPActivityExecutionStatus::Closed;
	}

	private function executeLikeNode(): ?int
	{
		// Expressions must not build the list: a substituted value could carry a condition kind nobody validated.
		$conditions = $this->getRawPropertyValue('Conditions');
		if (!is_array($conditions))
		{
			return null;
		}

		foreach ($conditions as $i => $condition)
		{
			if (is_array($condition) && $this->checkCondition($condition))
			{
				$this->outputPortId = $i;

				return CBPActivityExecutionStatus::Closed;
			}
		}

		return CBPActivityExecutionStatus::Closed;
	}

	private function checkCondition(array $conditionProps): bool
	{
		$runtime = $this->workflow->getRuntime();
		foreach ($conditionProps as $key => $value)
		{
			if ($runtime->includeActivityFile($key))
			{
				$instance = CBPActivityCondition::createInstance($key, $value);

				return (bool)$instance->evaluate($this);
			}
		}

		return true;
	}

	public function Cancel()
	{
		$flag = true;
		foreach ($this->arActivities as $activity)
		{
			if ($activity->executionStatus == CBPActivityExecutionStatus::Executing)
			{
				$flag = false;
				$this->workflow->CancelActivity($activity);
				break;
			}
			if (
				$activity->executionStatus == CBPActivityExecutionStatus::Canceling
				|| $activity->executionStatus == CBPActivityExecutionStatus::Faulting
			)
			{
				$flag = false;
				break;
			}
		}
		if (!$flag)
		{
			return CBPActivityExecutionStatus::Canceling;
		}
		return CBPActivityExecutionStatus::Closed;
	}

	protected function OnEvent(CBPActivity $sender)
	{
		$sender->RemoveStatusChangeHandler(self::ClosedEvent, $this);
		$this->workflow->CloseActivity($this);
	}

	public static function ValidateChild($childActivity, $bFirstChild = false)
	{
		$arErrors = [];
		$child = "CBP" . $childActivity;

		$bCorrect = false;
		while ($child <> '')
		{
			if ($child == "CBPIfElseBranchActivity")
			{
				$bCorrect = true;
				break;
			}
			$child = get_parent_class($child);
		}

		if (!$bCorrect)
		{
			$arErrors[] = ["code" => "WrongChildType", "message" => GetMessage("BPIEA_INVALID_CHILD_1")];
		}

		return array_merge($arErrors, parent::ValidateChild($childActivity, $bFirstChild));
	}

	public static function ValidateProperties($arTestProperties = [], CBPWorkflowTemplateUser $user = null)
	{
		$conditions = $arTestProperties['Conditions'] ?? null;
		if ($conditions === null || $conditions === [])
		{
			return parent::ValidateProperties($arTestProperties, $user);
		}

		if (!is_array($conditions) || array_filter($conditions, static fn($condition) => !is_array($condition)))
		{
			return [[
				'code' => 'NotInRange',
				'parameter' => 'Conditions',
				'message' => (new CBPArgumentOutOfRangeException('Conditions'))->getMessage(),
			]];
		}

		$errors = [];
		$runtime = CBPRuntime::GetRuntime();
		$conditionCodes = array_merge([], ...array_values(array_map('array_keys', $conditions)));
		$conditionActivities = $runtime->searchConditionActivities($conditionCodes);

		foreach ($conditions as $conditionProps)
		{
			foreach ($conditionProps as $key => $value)
			{
				if (array_key_exists(mb_strtolower($key), $conditionActivities) && $runtime->IncludeActivityFile($key))
				{
					$errors = array_merge(
						$errors,
						CBPActivityCondition::CallStaticMethod($key, 'ValidateProperties', [$value, $user]),
					);
				}
			}
		}

		return array_merge($errors, parent::ValidateProperties($arTestProperties, $user));
	}

	public static function GetPropertiesDialog($documentType, $activityName, $arWorkflowTemplate, $arWorkflowParameters,
		$arWorkflowVariables, $arCurrentValues = null, $formName = "")
	{
	}

	public static function GetPropertiesDialogValues($documentType, $activityName, &$arWorkflowTemplate,
		&$arWorkflowParameters, &$arWorkflowVariables, $arCurrentValues, &$arErrors)
	{
		return true;
	}

	public function collectUsages()
	{
		$usages = parent::collectUsages();
		foreach ($this->arActivities as $activity)
		{
			if ($activity->Condition instanceof CBPActivityCondition)
			{
				$usages = array_merge($usages, $activity->Condition->collectUsages($activity));
			}
		}
		return $usages;
	}
}
