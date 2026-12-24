<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc;

class CBPMixedCondition extends CBPActivityCondition
{
	private const MISSING_FIELD_PROPERTY = ['Type' => 'string', 'Multiple' => false];

	public $condition = null;

	public function __construct($condition)
	{
		$this->condition = $condition;
	}

	public function evaluate(CBPActivity $ownerActivity)
	{
		if (!$this->isConditionGroupExist())
		{
			return true;
		}

		$this->conditionGroupToArray();

		$rootActivity = $ownerActivity->getRootActivity();
		// The root still decides documents and conversion, while outputs are read as this pass of the owner saw them.
		$reader = $rootActivity->withFlowAdmissionOf($ownerActivity);

		$items = [];
		foreach ($this->condition as $cond)
		{
			[$property, $value] = $ownerActivity->getRuntimeProperty($cond['object'], $cond['field'], $reader);
			$fieldTypeObject = $this->getFieldTypeObject($rootActivity, $property);

			$conditionValue = self::additionalExtractValue($fieldTypeObject, $cond['value']);

			$items[] = [
				'joiner' => $this->getJoiner($cond),
				'operator' => $cond['operator'],
				'valueToCheck' => $value,
				'fieldType' => $fieldTypeObject,
				'value' => $cond['object'] ? $reader->parseValue($conditionValue, $property['Type'] ?? 'string') : null,
				'fieldName' => $property['Name'] ?? $cond['field'],
			];
		}

		$conditionGroup = new Bizproc\Activity\ConditionGroup([
			'items' => $items,
			'parameterDocumentId' => $rootActivity->getDocumentId(),
		]);

		$result = $conditionGroup->evaluate();
		if ($ownerActivity->workflow->isDebug())
		{
			$this->writeAutomationConditionLog($items, $conditionGroup->getEvaluateResults(), $result, $ownerActivity);
		}

		return $result;
	}

	public function collectUsages(CBPActivity $ownerActivity)
	{
		if (!$this->isConditionGroupExist())
		{
			return [];
		}

		$this->conditionGroupToArray();

		$usages = [];
		foreach ($this->condition as $cond)
		{
			if (!empty($cond['object']) && !empty($cond['field']))
			{
				$usage = Bizproc\Workflow\Template\SourceType::getObjectSourceType($cond['object'], $cond['field']);
				if ($usage !== null)
				{
					$usages[] = $usage;
				}
			}
			if (is_string($cond['value']))
			{
				$this->collectExpressionUsages($usages, $ownerActivity, $cond['value']);
			}
		}

		return $usages;
	}

	public static function GetPropertiesDialog(
		$documentType,
		$arWorkflowTemplate,
		$arWorkflowParameters,
		$arWorkflowVariables,
		$defaultValue,
		$arCurrentValues = null,
		$formName = "",
		$popupWindow = null,
		$currentSiteId = null,
		$arWorkflowConstants = null
	)
	{
		$runtime = CBPRuntime::getRuntime();
		$documentService = $runtime->getDocumentService();
		$arFieldTypes = $documentService->getDocumentFieldTypes($documentType);

		if (is_array($arCurrentValues))
		{
			$defaultValue = static::GetPropertiesDialogValues(
				$documentType,
				$arWorkflowTemplate,
				$arWorkflowParameters,
				$arWorkflowVariables,
				$arCurrentValues,
				$errors,
				$arWorkflowConstants
			);
		}

		$arCurrentValues = ['conditions' => []];
		if (is_array($defaultValue))
		{
			foreach ($defaultValue as $cond)
			{
				$property = static::getDialogProperty(
					$cond['object'],
					$cond['field'],
					$documentType,
					$arWorkflowTemplate,
					$arWorkflowParameters,
					$arWorkflowVariables,
					$arWorkflowConstants
				);
				if ($property)
				{
					$cond['__property__'] = $property;
					$arCurrentValues['conditions'][] = $cond;
				}
				elseif (self::hasSource($cond))
				{
					// The source field is gone: show the condition marked instead of dropping it silently.
					$cond['__property__'] = self::MISSING_FIELD_PROPERTY;
					$cond['__missing__'] = true;
					$arCurrentValues['conditions'][] = $cond;
				}
			}
		}
		if (!$arCurrentValues['conditions'])
		{
			$arCurrentValues['conditions'][] = ['operator' => '!empty'];
		}

		return $runtime->ExecuteResourceFile(
			__FILE__,
			'properties_dialog.php',
			[
				'arCurrentValues' => $arCurrentValues,
				'documentService' => $documentService,
				'documentType' => $documentType,
				'arProperties' => $arWorkflowParameters,
				'arVariables' => $arWorkflowVariables,
				'formName' => $formName,
				'arFieldTypes' => $arFieldTypes,
			]
		);
	}

	public static function GetPropertiesDialogValues(
		$documentType,
		$arWorkflowTemplate,
		$arWorkflowParameters,
		$arWorkflowVariables,
		$arCurrentValues,
		&$errors,
		$arWorkflowConstants = null
	)
	{
		$errors = [];

		if (!array_key_exists('mixed_condition', $arCurrentValues) || !is_array($arCurrentValues['mixed_condition']))
		{
			$errors[] = [
				'code' => '',
				'message' => \Bitrix\Main\Localization\Loc::getMessage('BPMC_EMPTY_CONDITION'),
			];

			return null;
		}

		$result = [];
		foreach ($arCurrentValues['mixed_condition'] as $index => $condition)
		{
			$property = static::getDialogProperty(
				$condition['object'],
				$condition['field'],
				$documentType,
				$arWorkflowTemplate,
				$arWorkflowParameters,
				$arWorkflowVariables,
				$arWorkflowConstants
			);

			if (!$property)
			{
				if (!self::hasSource($condition))
				{
					continue;
				}

				// The source field is gone: keep the condition as it was until another field is picked.
				// Without the kept value the row came with its own input, so its raw value is taken as is.
				$value =
					array_key_exists('missing_value', $condition)
						? self::getMissingFieldValue($condition)
						: self::getScalarValue($arCurrentValues['mixed_condition_value_' . $index] ?? null)
				;
				$result[] = [
					'object' => $condition['object'],
					'field' => $condition['field'],
					'operator' => (string)($condition['operator'] ?? ''),
					'value' => $value,
					'joiner' => (int)($condition['joiner'] ?? 0),
				];

				continue;
			}

			$inputResult = static::getConditionFieldInputValue(
				$condition['operator'],
				$documentType,
				$property,
				'mixed_condition_value_' . $index,
				$arCurrentValues,
			);
			if (!$inputResult->isSuccess())
			{
				foreach ($inputResult->getErrors() as $error)
				{
					$errors[] = [
						'message' => $error->getMessage(),
						'code' => $error->getCode(),
					];
				}
			}

			$result[] = [
				'object' => $condition['object'],
				'field' => $condition['field'],
				'operator' => $condition['operator'],
				'value' => $inputResult->getData()['value'] ?? '',
				'joiner' => (int)($condition['joiner'] ?? 0),
			];
		}

		if (count($result) <= 0)
		{
			$errors[] = [
				'code' => '',
				'message' => \Bitrix\Main\Localization\Loc::getMessage('BPMC_EMPTY_CONDITION'),
			];

			return null;
		}

		return $result;
	}

	private static function getMissingFieldValue(array $condition)
	{
		if (!isset($condition['missing_value']) || !is_string($condition['missing_value']))
		{
			return '';
		}

		try
		{
			$value = \Bitrix\Main\Web\Json::decode($condition['missing_value']);
		}
		catch (\Bitrix\Main\ArgumentException)
		{
			return '';
		}

		return self::getScalarValue($value);
	}

	private static function getScalarValue($value)
	{
		if (is_scalar($value))
		{
			return $value;
		}

		if (is_array($value) && array_filter($value, static fn($item) => !is_scalar($item)) === [])
		{
			return $value;
		}

		return '';
	}

	private static function hasSource($condition): bool
	{
		return
			is_array($condition)
			&& is_string($condition['object'] ?? null)
			&& $condition['object'] !== ''
			&& is_string($condition['field'] ?? null)
			&& $condition['field'] !== ''
		;
	}

	/**
	 * The editor of the type on the form built by the properties map of the branch: the saved rows, each with
	 * the property of its source and a caption; the sources are picked in the value selector of the designer.
	 * A row whose source no longer resolves stays marked, with the string stub for its property and the source as
	 * its caption, as the old dialog shows it, so the resave keeps it; a row without a source is dropped. A row of
	 * a global the user may not read, or one not visible to the document type, stays with only the type of the
	 * global.
	 */
	public static function getMapEditor(array $documentType, mixed $value, array $context): ?array
	{
		$template = is_array($context['Template'] ?? null) ? $context['Template'] : [];
		$parameters = is_array($context['TemplateParameters'] ?? null) ? $context['TemplateParameters'] : [];
		$variables = is_array($context['TemplateVariables'] ?? null) ? $context['TemplateVariables'] : [];
		$constants = is_array($context['TemplateConstants'] ?? null) ? $context['TemplateConstants'] : [];

		$data = [];
		if (array_key_exists('Template', $context))
		{
			$data = [
				'DocumentType' => $documentType,
				'Messages' => \Bitrix\Main\Localization\Loc::loadLanguageFile(__DIR__ . '/properties_dialog.php'),
			];
		}

		$editorValue = null;
		if ($value !== null)
		{
			$userId = null;
			$conditions = [];
			foreach (is_array($value) ? $value : [] as $condition)
			{
				if (!is_array($condition))
				{
					continue;
				}

				$object = (string)($condition['object'] ?? '');
				$field = (string)($condition['field'] ?? '');
				unset($condition['__property__'], $condition['__missing__'], $condition['caption']);
				if ($object === '' || $field === '')
				{
					continue;
				}

				$property = null;
				$globals = self::getMapEditorGlobals($object);
				if ($globals)
				{
					$global = $globals::getById($field);
					if ($global)
					{
						$userId ??= (int)(new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser))->getId();
						// The row stays for the resave to keep it; its property with the value only for a reader,
						// the others get only the type, so the operator and the value of the row render as saved.
						$property = $globals::getReadableById($field, $documentType, $userId)
							?? self::getMapEditorGlobalType($global)
						;
					}
				}
				else
				{
					$property = static::getDialogProperty(
						$object,
						$field,
						$documentType,
						$template,
						$parameters,
						$variables,
						$constants,
					);
				}

				if ($property)
				{
					$condition['__property__'] = $property;
				}
				else
				{
					// The source is gone: the row stays marked, as the old dialog shows it, until another is picked.
					$condition['__property__'] = self::MISSING_FIELD_PROPERTY;
					$condition['__missing__'] = true;
				}

				$condition['caption'] = is_string($property['Name'] ?? null) && $property['Name'] !== ''
					? $property['Name']
					: $object . ':' . $field
				;
				$conditions[] = $condition;
			}

			$editorValue = ['conditions' => $conditions ?: [['operator' => '!empty']]];
		}

		return [
			'Editor' => 'mixed',
			'Data' => $data,
			'Value' => $editorValue,
			'Offered' => true,
		];
	}

	/**
	 * The manager of the globals a row of the editor takes its source from, null for any other source.
	 *
	 * @return class-string<Bizproc\Workflow\Type\GlobalsManager>|null
	 */
	private static function getMapEditorGlobals(string $object): ?string
	{
		return match ($object)
		{
			'GlobalVar' => Bizproc\Workflow\Type\GlobalVar::class,
			'GlobalConst' => Bizproc\Workflow\Type\GlobalConst::class,
			default => null,
		};
	}

	/**
	 * The type of a global the user may not read: no name, value, options or settings of the global.
	 */
	private static function getMapEditorGlobalType(array $global): array
	{
		return [
			'Type' => is_string($global['Type'] ?? null) && $global['Type'] !== '' ? $global['Type'] : 'string',
			'Multiple' => \CBPHelper::getBool($global['Multiple'] ?? false),
		];
	}

	private static function getDialogProperty(
		$object,
		$field,
		$documentType,
		$template,
		$parameters,
		$variables,
		$constants
	): ?array
	{
		switch ($object)
		{
			case 'Template':
			case 'Parameter':
				return $parameters[$field] ?? null;
			case 'Variable':
				return $variables[$field]?? null;
			case 'Constant':
				if (is_array($constants))
				{
					return $constants[$field] ?? null;
				}
				break;
			case 'GlobalConst':
				return Bizproc\Workflow\Type\GlobalConst::getById($field);
			case 'GlobalVar':
				return Bizproc\Workflow\Type\GlobalVar::getById($field);
			case 'Document':
				static $fields;
				if (!$fields)
				{
					$documentService = CBPRuntime::getRuntime()->getDocumentService();
					$fields = $documentService->getDocumentFields($documentType);
				}

				return $fields[$field] ?? null;
			default:
				return self::findActivityProperty($object, $field, $template);
		}

		return null;
	}

	private static function findActivityProperty($object, $field, array $template): ?array
	{
		$activity = self::findTemplateActivity($template, $object);
		if (!$activity)
		{
			return null;
		}

		$props = \CBPRuntime::getRuntime()->getActivityReturnProperties($activity);

		return self::resolveActivityProperty($props, $field);
	}

	private static function resolveActivityProperty(array $props, string $field): ?array
	{
		if (isset($props[$field]))
		{
			return $props[$field];
		}

		if (!str_contains($field, '.'))
		{
			return null;
		}

		[$parentField, $fieldName] = explode('.', $field, 2);
		if (!isset($props[$parentField]))
		{
			return null;
		}

		$property = $props[$parentField];

		if (($property['Type'] ?? '') === Bizproc\FieldType::DOCUMENT && $fieldName)
		{
			$documentType = CBPHelper::normalizeComplexDocumentId($property['Default']);
			if ($documentType)
			{
				$documentService = CBPRuntime::getRuntime()->getDocumentService();
				$documentFields = $documentService->getDocumentFields($documentType);

				return $documentFields[$fieldName] ?? null;
			}
		}

		if (($property['Type'] ?? '') === Bizproc\FieldType::JSON && isset($property['BaseType']))
		{
			$property['Type'] = $property['BaseType'];

			return $property;
		}

		return null;
	}

	private static function findTemplateActivity(array $template, $id)
	{
		foreach ($template as $activity)
		{
			if ($activity['Name'] === $id)
			{
				return $activity;
			}
			if (is_array($activity['Children'] ?? null))
			{
				$found = self::findTemplateActivity($activity['Children'], $id);
				if ($found)
				{
					return $found;
				}
			}
		}

		return null;
	}

	protected function getJoiner($condition): int
	{
		return empty($condition['joiner']) ? static::CONDITION_JOINER_AND : static::CONDITION_JOINER_OR;
	}

	private static function additionalExtractValue(Bizproc\FieldType $fieldType, $value)
	{
		if ($fieldType->getType() === 'user' && is_string($value))
		{
			if (strpos($value, '[') !== false || strpos($value, '{') !== false)
			{
				$errors = [];
				$value = \CBPHelper::UsersStringToArray($value, $fieldType->getDocumentType(), $errors);
			}
		}

		return $value;
	}
}
