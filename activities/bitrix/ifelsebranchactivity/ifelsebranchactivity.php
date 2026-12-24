<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Integration\AiAssistant\ActivityAiAutoDescriber;
use Bitrix\Bizproc\Public\Activity\Interface\HistorySettingTitlesProvider;
use Bitrix\Main\Localization\Loc;

$runtime = CBPRuntime::GetRuntime();
$runtime->IncludeActivityFile('SequenceActivity');

/** @property-read CBPActivityCondition Condition */
class CBPIfElseBranchActivity extends CBPSequenceActivity implements
	HistorySettingTitlesProvider,
	IBPConfigurableActivity
{
	private const DEFAULT_CONDITION_TYPE = 'truecondition';
	private const KEEP_FIELD_NAME = 'condition_keep';

	private const SUBMIT_EDIT = 'edit';
	private const SUBMIT_KEEP = 'keep';
	private const SUBMIT_BLOCK = 'block';

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = [
			"Title" => "",
			"Condition" => null,
		];
	}

	public static function getHistorySettingTitles(): array
	{
		Loc::loadMessages(__DIR__ . '/properties_dialog.php');

		return [
			'Condition' => Loc::getMessage('BPIEBA_CONDITION') ?? '',
		];
	}

	/**
	 * The form of the new designer: the select of the condition type and one custom field the renderer of the
	 * branch draws as the editor of the selected type. The form posts the field names of the old dialogs of the
	 * conditions, so the save stays with {@see self::GetPropertiesDialogValues()}; neither field is a property.
	 *
	 * A saved type the form may not edit stays selected and is shown read-only: `keep` posts the flag that leaves
	 * the condition untouched, `block` (executable code without the right to write it) posts an empty type.
	 */
	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		if (($context[ActivityAiAutoDescriber::CONTEXT_AI_DESCRIPTION] ?? false) === true)
		{
			return [];
		}

		Loc::loadMessages(__DIR__ . '/properties_dialog.php');

		$runtime = CBPRuntime::getRuntime();
		$conditions = $runtime->searchActivitiesByType('condition', $documentType);
		$properties = is_array($context['Properties'] ?? null) ? $context['Properties'] : [];
		$savedType = self::findSavedConditionType($conditions, $properties);

		$user = ($context['User'] ?? null) instanceof CBPWorkflowTemplateUser
			? $context['User']
			: new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser)
		;
		$editorContext = ['User' => $user] + $context;

		$options = [];
		$types = [];
		$blockedType = null;
		foreach ($conditions as $code => $description)
		{
			$isSaved = $code === $savedType;
			$runtime->includeActivityFile($code);
			$className = 'CBP' . $code;
			$hasEditor = is_callable([$className, 'getMapEditor']);
			$editor = $hasEditor
				? $className::getMapEditor($documentType, $isSaved ? $properties[$code] : null, $editorContext)
				: null
			;
			$isOffered = is_array($editor) && $editor['Offered'] && empty($description['EXCLUDED']);
			$name = (string)($description['NAME'] ?? $code);

			if (!$isSaved)
			{
				if ($isOffered)
				{
					$options[$code] = $name;
					$types[$code] = self::buildMapType($editor, self::SUBMIT_EDIT);
				}

				continue;
			}

			$submit = self::SUBMIT_KEEP;
			if (
				is_callable([$className, 'requiresAdminToAuthor'])
				&& $className::requiresAdminToAuthor()
				&& !$user->canWriteExecutableCode()
			)
			{
				$submit = self::SUBMIT_BLOCK;
			}
			elseif ($isOffered)
			{
				$submit = self::SUBMIT_EDIT;
			}

			if ($submit === self::SUBMIT_BLOCK)
			{
				$options[''] = $name;
				$blockedType = $code;
			}
			else
			{
				$options[$code] = $name;
			}
			$types[$code] = $hasEditor && is_array($editor)
				? self::buildMapType($editor, $submit)
				: ['Editor' => 'unsupported', 'Submit' => $submit, 'Data' => [], 'Value' => null]
			;
		}

		$selected = match (true)
		{
			$blockedType !== null => '',
			$savedType !== null => $savedType,
			isset($options[self::DEFAULT_CONDITION_TYPE]) => self::DEFAULT_CONDITION_TYPE,
			default => (string)(array_key_first($options) ?? ''),
		};

		return [
			'Condition' => [
				'Name' => Loc::getMessage('BPIEBA_CONDITION'),
				'FieldName' => 'condition_type',
				'Type' => FieldType::SELECT,
				'Required' => true,
				'AllowSelection' => false,
				'Options' => $options,
				'Getter' => static fn(): string => $selected,
			],
			'ConditionEditor' => [
				'Name' => Loc::getMessage('BPIEBA_PD_CONDITION_EDITOR'),
				'FieldName' => 'condition_editor',
				'Type' => FieldType::CUSTOM,
				'CustomType' => 'ifElseBranchCondition',
				'Settings' => [
					'Types' => $types,
					'BlockedType' => $blockedType,
					'KeepFieldName' => self::KEEP_FIELD_NAME,
					'Phrases' => [
						'Blocked' => Loc::getMessage('BPIEBA_PD_BLOCKED_TYPE'),
						'ReadOnly' => Loc::getMessage('BPIEBA_PD_READ_ONLY_TYPE'),
						'EmptySource' => Loc::getMessage('BPIEBA_PD_EMPTY_SOURCE'),
						'LoadError' => Loc::getMessage('BPIEBA_PD_EDITOR_LOAD_ERROR'),
						'JoinerAria' => Loc::getMessage('BPIEBA_PD_JOINER_ARIA_LABEL'),
					],
				],
			],
		];
	}

	private static function buildMapType(array $editor, string $submit): array
	{
		return [
			'Editor' => (string)$editor['Editor'],
			'Submit' => $submit,
			'Data' => $editor['Data'] ?? [],
			'Value' => $editor['Value'] ?? null,
		];
	}

	/**
	 * The rule of the old dialog: the first property of the node that is a code of a condition type, the types
	 * excluded for the document type included.
	 */
	private static function findSavedConditionType(array $conditions, array $properties): ?string
	{
		foreach (array_keys($properties) as $key)
		{
			if (is_string($key) && array_key_exists($key, $conditions))
			{
				return $key;
			}
		}

		return null;
	}

	public function execute()
	{
		$rootNode = $this->getRootActivity();
		if (!($rootNode instanceof CBPNodeWorkflowActivity))
		{
			return parent::execute();
		}

		$condition = $this->Condition;
		$isTrue = $condition?->evaluate($this) ?? true;

		$this->outputPortId = $isTrue ? 0 : 1;

		return CBPActivityExecutionStatus::Closed;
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

	public function InitializeFromArray($arParams)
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

	public static function ValidateProperties($arTestProperties = [], CBPWorkflowTemplateUser $user = null)
	{
		$arErrors = [];

		$runtime = CBPRuntime::GetRuntime();
		$propertyCodes = is_array($arTestProperties) ? array_keys($arTestProperties) : [];
		$arActivities = $runtime->searchConditionActivities($propertyCodes);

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
			}
		}

		return array_merge($arErrors, parent::ValidateProperties($arTestProperties, $user));
	}

	public static function getAiPassthroughSettingNames(array $documentType): array
	{
		// Condition codes are stored as property keys; take them from the same source as the graph.
		return \Bitrix\Bizproc\Integration\AiAssistant\ConditionSettingNames::all($documentType);
	}

	/**
	 * A branch restricts only the condition kinds whose payload is executable: every other kind is a comparison
	 * the agent may compose, and the shared resolver answers which is which.
	 */
	public static function getAiRestrictedSettingNames(array $documentType): array
	{
		return \Bitrix\Bizproc\Integration\AiAssistant\ConditionSettingNames::executable($documentType);
	}

	public static function GetPropertiesDialog(
		$documentType, $activityName, $arWorkflowTemplate, $arWorkflowParameters, $arWorkflowVariables,
		$arCurrentValues = null, $formName = "", $popupWindow = null, $currentSiteId = null, $arWorkflowConstants = null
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

		$defaultCondition = "truecondition";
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

	public static function GetPropertiesDialogValues(
		$documentType, $activityName, &$arWorkflowTemplate, &$arWorkflowParameters, &$arWorkflowVariables,
		$arCurrentValues, &$arErrors, $arWorkflowConstants = null
	)
	{
		$runtime = CBPRuntime::GetRuntime();
		$arActivities = $runtime->SearchActivitiesByType("condition", $documentType);

		if (!array_key_exists($arCurrentValues["condition_type"], $arActivities))
		{
			$arErrors[] = [
				"code" => "",
				"message" => GetMessage("BPIEBA_EMPTY_TYPE"),
			];

			return false;
		}

		$arCurrentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
		if (!is_array($arCurrentActivity["Properties"]))
		{
			$arCurrentActivity["Properties"] = [];
		}

		if (self::isSavedConditionKept($arActivities, $arCurrentActivity["Properties"], $arCurrentValues))
		{
			return true;
		}

		foreach ($arActivities as $key => $value)
		{
			if (array_key_exists($key, $arCurrentActivity["Properties"]))
			{
				unset($arCurrentActivity["Properties"][$key]);
			}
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
			$arCurrentActivity["Properties"][$arCurrentValues["condition_type"]] = $condition;

			return true;
		}

		return false;
	}

	/**
	 * The form of the new designer shows a saved type it may not edit read-only and posts the flag instead of the
	 * fields of the condition: the condition then stays as it is. The flag counts only for the saved type and,
	 * for executable code, only for the user who may write it.
	 */
	private static function isSavedConditionKept(array $conditions, array $properties, array $currentValues): bool
	{
		if (($currentValues[self::KEEP_FIELD_NAME] ?? null) !== 'Y')
		{
			return false;
		}

		$savedType = self::findSavedConditionType($conditions, $properties);
		if ($savedType === null || ($currentValues['condition_type'] ?? null) !== $savedType)
		{
			return false;
		}

		$runtime = CBPRuntime::getRuntime();
		$runtime->includeActivityFile($savedType);
		$className = 'CBP' . $savedType;
		if (is_callable([$className, 'requiresAdminToAuthor']) && $className::requiresAdminToAuthor())
		{
			return (new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser))->canWriteExecutableCode();
		}

		return true;
	}

	public function collectUsages()
	{
		$usages = parent::collectUsages();
		foreach ($this->arProperties as $property)
		{
			if ($property instanceof CBPActivityCondition)
			{
				$usages = array_merge($usages, $property->collectUsages($this));
			}
		}

		return $usages;
	}
}
