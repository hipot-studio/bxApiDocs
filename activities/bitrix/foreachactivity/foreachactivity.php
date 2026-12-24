<?php

if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\BaseType\Value\IterableValue;
use Bitrix\Bizproc\BaseType\Value\IterableValueCursor;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Public\Activity\Interface\HistorySettingTitlesProvider;
use Bitrix\Bizproc\Workflow\Template\SourceType;
use Bitrix\Bizproc\Workflow\Type\GlobalConst;
use Bitrix\Bizproc\Workflow\Type\GlobalVar;
use Bitrix\Main\Localization\Loc;

class CBPForEachActivity extends CBPCompositeActivity implements
	IBPActivityEventListener,
	HistorySettingTitlesProvider,
	IBPConfigurableActivity
{
	private const VALUE_RETURN_PROPERTIES = 'ValueReturnProperties';
	private const VALUE_PROPERTY = 'Value';

	private $values;
	private $valuesKeys;
	/**
	 * The walk over the own copy of the iterable source: the copy is held by the cursor only and keeps the items of
	 * the walk, the source is left untouched.
	 */
	private ?IterableValueCursor $iterableCursor = null;
	/** The count of the items the cursor has given, the `Key` of the next pass. */
	private int $iterationKey = 0;

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = [
			'Title' => '',
			'Variable' => null,
			'Object' => null,

			//return
			'Key' => null,
			'Value' => null,
		];
	}

	public static function getHistorySettingTitles(): array
	{
		Loc::loadMessages(__DIR__ . '/properties_dialog.php');

		return [
			'Variable' => Loc::getMessage('BPFEA_PD_SOURCE') ?? '',
			'Object' => Loc::getMessage('BPFEA_PD_SOURCE') ?? '',
		];
	}

	public function executeWithPayload(\Bitrix\Bizproc\Internal\Entity\Workflow\ExecutionPayload $payload)
	{
		if (($this->getRootActivity() instanceof CBPNodeWorkflowActivity) && $payload->getInputPort() === 0)
		{
			$this->clearResults();
		}

		if ($this->TryNextIteration())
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

		if (!$this->TryNextIteration())
		{
			$this->workflow->CloseActivity($this);
		}
	}

	private function TryNextIteration()
	{
		$this->outputPortId = 1;

		if (
			($this->executionStatus === CBPActivityExecutionStatus::Canceling)
			|| ($this->executionStatus === CBPActivityExecutionStatus::Faulting)
		)
		{
			return false;
		}

		if ($this->values === null && $this->iterableCursor === null)
		{
			if ($this->Object === null)
			{
				$object = 'Variable';
				$this->Object = 'Variable';
			}
			else
			{
				$object = $this->Object;
			}
			$field = $this->Variable;

			[$property, $value] = $this->getRuntimeProperty($object, $field, $this);

			if ($value instanceof IterableValue)
			{
				$copy = clone $value;
				$this->iterableCursor = $copy->cursor();
				$this->iterationKey = 0;
				$this->setPropertiesTypes(['Value' => $copy->itemType()]);
			}
			else
			{
				$this->values = [];
				if ($value)
				{
					$this->values = (array)$value;
					$this->valuesKeys = array_keys($this->values);
					if ($property && isset($property['Type']))
					{
						$property['Multiple'] = false;
						$this->setPropertiesTypes(['Value' => $property]);
					}
				}
			}
		}

		if ($this->iterableCursor !== null)
		{
			// the item of the pass is computed now, at the start of its own iteration
			$item = $this->iterableCursor->next();
			if ($item === null)
			{
				return false;
			}

			$this->Key = $this->iterationKey++;
			$this->Value = $item->value();
		}
		else
		{
			if (!count($this->values))
			{
				return false;
			}

			$this->Key = array_shift($this->valuesKeys);
			$this->Value = array_shift($this->values);
		}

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

	protected function reInitialize()
	{
		parent::reInitialize();

		if (!($this->getRootActivity() instanceof CBPNodeWorkflowActivity))
		{
			$this->clearResults();
		}
	}

	protected function clearResults(): void
	{
		$this->values = null;
		$this->iterableCursor = null;
		$this->iterationKey = 0;
		$this->Key = null;
		$this->Value = null;
	}

	/**
	 * The form of the new designer: one `custom` field drawn by the activity's own renderer as the picker of the
	 * source. It posts `variable` and `object`, the keys of the old dialog, so the save stays with
	 * {@see self::GetPropertiesDialogValues()}. The source is required, but an empty one is refused by the server
	 * (`emptyVariable`), as in the old dialog, so the form does not validate it.
	 */
	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		Loc::loadMessages(__DIR__ . '/properties_dialog.php');

		return [
			'Variable' => [
				'Name' => Loc::getMessage('BPFEA_PD_SOURCE'),
				'FieldName' => 'variable',
				'Type' => FieldType::CUSTOM,
				'CustomType' => 'forEachSource',
				'Required' => true,
				'Settings' => [
					'Phrases' => [
						'Choose' => Loc::getMessage('BPFEA_PD_CHOOSE_SOURCE'),
						'ProcessData' => Loc::getMessage('BPFEA_PD_SOURCE_PROCESS_DATA'),
						'GlobalVar' => Loc::getMessage('BPFEA_PD_SOURCE_GLOBAL_VAR'),
						'GlobalConst' => Loc::getMessage('BPFEA_PD_SOURCE_GLOBAL_CONST'),
						'Document' => Loc::getMessage('BPFEA_PD_SOURCE_DOCUMENT'),
					],
					// Only the form reads the lists, and it is the one reader that passes the template.
					'Sources' => array_key_exists('Template', $context)
						? self::collectSources($documentType)
						: [
							SourceType::GlobalVariable => [],
							SourceType::GlobalConstant => [],
							SourceType::DocumentField => [],
						],
				],
				'Getter' => self::sourceGetter(),
			],
		];
	}

	/**
	 * The saved pair as a reference, so that the broken links of the node are tied to this field as to any other.
	 */
	private static function sourceGetter(): Closure
	{
		return static function($dialog, $property, $activity): string {
			$properties = is_array($activity['Properties'] ?? null) ? $activity['Properties'] : [];
			$field = $properties['Variable'] ?? null;
			if (!is_string($field) || $field === '')
			{
				return '';
			}

			$object = $properties['Object'] ?? null;
			if (!is_string($object) || $object === '')
			{
				$object = SourceType::Variable;
			}

			return '{=' . $object . ':' . $field . '}';
		};
	}

	/**
	 * The sources the value selector of the editor does not offer on every template: the globals visible to the
	 * document type and the fields of the document - the same lists {@see self::existField()} checks against.
	 * The globals are listed only to the user who may read them: the form is also opened by a grant on the node
	 * or by viewing a system template, which do not give that right.
	 *
	 * @return array<string, list<array{id: string, name: string}>>
	 */
	private static function collectSources(array $documentType): array
	{
		$documentFields = CBPRuntime::getRuntime()->getDocumentService()->GetDocumentFields($documentType);
		$userId = (int)(new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser))->getId();

		return [
			SourceType::GlobalVariable => GlobalVar::canUserRead($documentType, $userId)
				? self::toSourceItems(GlobalVar::getAll($documentType))
				: [],
			SourceType::GlobalConstant => GlobalConst::canUserRead($documentType, $userId)
				? self::toSourceItems(GlobalConst::getAll($documentType))
				: [],
			SourceType::DocumentField => self::toSourceItems(is_array($documentFields) ? $documentFields : []),
		];
	}

	/**
	 * @return list<array{id: string, name: string}>
	 */
	private static function toSourceItems(array $properties): array
	{
		$items = [];
		foreach ($properties as $id => $property)
		{
			$id = (string)$id;
			$name = is_array($property) ? trim((string)($property['Name'] ?? '')) : '';
			$items[] = ['id' => $id, 'name' => $name !== '' ? $name : $id];
		}

		return $items;
	}

	/**
	 * `ValueReturnProperties` is declared beside the two source bindings although the schema describes it as a
	 * computed name: the declaration is what makes the derived descriptor the dialog's on the agent write path
	 * ({@see \Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Service\AiAssistantDraftConverterService::applyAdditionalResult()}
	 * owns a marker key only when the activity declares it), so a value an agent composed is dropped before the
	 * server recomputes the descriptor or restores the published one. Without it the agent's own value would be
	 * written to the template, and the blocks after the loop would read the fields of an element that is not
	 * there.
	 */
	public static function getAiPassthroughSettingNames(array $documentType): array
	{
		return ['Variable', 'Object', self::VALUE_RETURN_PROPERTIES];
	}

	public static function GetPropertiesDialog(
		$documentType,
		$activityName,
		$arWorkflowTemplate,
		$arWorkflowParameters,
		$arWorkflowVariables,
		$arCurrentValues = null,
		$formName = ""
	)
	{
		$arWorkflowVariables = is_array($arWorkflowVariables) ? $arWorkflowVariables : [];

		if (!is_array($arCurrentValues))
		{
			$arCurrentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
			if (is_array($arCurrentActivity['Properties']))
			{
				$arCurrentValues = [
					'variable' => $arCurrentActivity['Properties']['Variable'] ?? null,
					'object' => $arCurrentActivity['Properties']['Object'] ?? null,
				];
			}
		}

		if (!is_array($arCurrentValues))
		{
			$arCurrentValues = [
				'variable' => null,
				'object' => null,
			];
		}

		$dialog = new \Bitrix\Bizproc\Activity\PropertiesDialog(
			__FILE__,
			[
				'documentType' => $documentType,
				'activityName' => $activityName,
				'workflowTemplate' => $arWorkflowTemplate,
				'workflowParameters' => $arWorkflowParameters,
				'currentValues' => $arCurrentValues,
				'formName' => $formName,
			]
		);

		$dialog->setRuntimeData([
			"arCurrentValues" => $arCurrentValues,
			'workflowVariables' => $arWorkflowVariables,
		]);

		return $dialog;
	}

	public static function GetPropertiesDialogValues(
		$documentType,
		$activityName,
		&$arWorkflowTemplate,
		&$arWorkflowParameters,
		&$arWorkflowVariables,
		$arCurrentValues,
		&$arErrors,
		$arWorkflowConstants
	)
	{
		$arWorkflowVariables = is_array($arWorkflowVariables) ? $arWorkflowVariables : [];

		$properties = [
			'Variable' => null,
			'Object' => null,
		];

		$variableValue = $arCurrentValues['variable'] ?? '';
		$objectValue = $arCurrentValues['object'] ?? 'Variable';
		$wfFields = [
			\Bitrix\Bizproc\Workflow\Template\SourceType::Parameter => $arWorkflowParameters,
			\Bitrix\Bizproc\Workflow\Template\SourceType::Variable => $arWorkflowVariables,
			\Bitrix\Bizproc\Workflow\Template\SourceType::Constant => $arWorkflowConstants,
			\Bitrix\Bizproc\Workflow\Template\SourceType::Activity => $arWorkflowTemplate,
		];

		if (static::existField($variableValue, $objectValue, $documentType, $wfFields))
		{
			$properties = [
				'Variable' => $variableValue,
				'Object' => $objectValue,
			];
		}

		$user = new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser);
		$arErrors = self::validateProperties($properties, $user);

		if (count($arErrors) > 0)
		{
			return false;
		}

		$valueReturnProperties = self::resolveValueReturnProperties(
			$arWorkflowTemplate,
			(string)($properties['Object'] ?? ''),
			(string)($properties['Variable'] ?? ''),
		);
		if ($valueReturnProperties !== null)
		{
			$properties[self::VALUE_RETURN_PROPERTIES] = $valueReturnProperties;
		}

		$arCurrentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
		$arCurrentActivity['Properties'] = $properties;

		return true;
	}

	private static function resolveValueReturnProperties(array $arWorkflowTemplate, string $object, string $field): ?array
	{
		if ($object === '' || $field === '')
		{
			return null;
		}

		$source = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $object);
		if (!is_array($source))
		{
			return null;
		}

		$sourceProperties = CBPRuntime::getRuntime()->getActivityReturnProperties($source);
		$sourceProperty = $sourceProperties[$field] ?? null;
		if (
			!is_array($sourceProperty)
			|| ($sourceProperty['Type'] ?? null) !== \Bitrix\Bizproc\FieldType::DOCUMENT
			|| !is_array($sourceProperty['Default'] ?? null)
			|| ($sourceProperty['Multiple'] ?? false) !== true
		)
		{
			return null;
		}

		$name = trim((string)($sourceProperty['Name'] ?? ''));

		return [
			self::VALUE_PROPERTY => [
				'Type' => \Bitrix\Bizproc\FieldType::DOCUMENT,
				'Name' => $name !== '' ? $name : GetMessage('BPFEA_DESCR_RETURN_VALUE'),
				'Default' => $sourceProperty['Default'],
				'Multiple' => false,
			],
		];
	}

	private static function existField(string $field, string $object, array $documentType, array $wfFields = []): bool
	{
		if (!$field)
		{
			return false;
		}

		if (
			$object === \Bitrix\Bizproc\Workflow\Template\SourceType::Parameter
			|| $object === \Bitrix\Bizproc\Workflow\Template\SourceType::Variable
			|| $object === \Bitrix\Bizproc\Workflow\Template\SourceType::Constant
		)
		{
			return array_key_exists($field, $wfFields[$object]);
		}

		if ($object === \Bitrix\Bizproc\Workflow\Template\SourceType::GlobalVariable)
		{
			return (bool)\Bitrix\Bizproc\Workflow\Type\GlobalVar::getVisibleById($field, $documentType);
		}
		if ($object === \Bitrix\Bizproc\Workflow\Template\SourceType::GlobalConstant)
		{
			return (bool)\Bitrix\Bizproc\Workflow\Type\GlobalConst::getVisibleById($field, $documentType);
		}
		if ($object === \Bitrix\Bizproc\Workflow\Template\SourceType::DocumentField)
		{
			$documentService = CBPRuntime::getRuntime()->getDocumentService();
			$documentFields = $documentService->GetDocumentFields($documentType);

			return array_key_exists($field, $documentFields);
		}

		if (CBPActivity::findActivityInTemplate(
			$wfFields[\Bitrix\Bizproc\Workflow\Template\SourceType::Activity],
			$object
		))
		{
			return true;
		}

		return false;
	}

	public static function validateProperties($arTestProperties = [], CBPWorkflowTemplateUser $user = null)
	{
		$errors = [];
		if (empty($arTestProperties['Variable']))
		{
			$errors[] = [
				'code' => 'emptyVariable',
				'message' => GetMessage('BPFEA_NO_SOURCE'),
			];
		}

		return array_merge($errors, parent::ValidateProperties($arTestProperties, $user));
	}

	public function collectUsages()
	{
		$usages = parent::collectUsages();
		if (!empty($this->arProperties['Variable']))
		{
			$field = $this->arProperties['Variable'];
			$object = $this->arProperties['Object'] ?? 'Variable';

			$usages[] = $this->getObjectSourceType($object, $field);
		}

		return $usages;
	}
}
