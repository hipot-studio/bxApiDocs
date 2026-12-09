<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Public\Activity\Interface\DocumentFieldsPropertyProvider;
use Bitrix\Bizproc\Public\Entity\Document\DocumentComplexType;
use Bitrix\Bizproc\Public\Service\TestRun\TestRunService;
use Bitrix\Bizproc\Result\ResultDto;
use Bitrix\Main\Localization\Loc;

/**
 * @property-write string|null ErrorMessage
 * @property-write int|null ItemId
 */
class CBPCreateDocumentActivity extends CBPActivity implements DocumentFieldsPropertyProvider
{
	const EXECUTION_MAX_DEPTH = 1;
	private static $executionDepth = [];

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = [
			'Title' => '',
			'Fields' => null,
			'ItemId' => 0,
		//return
			'ErrorMessage' => null,
		];

		$this->setPropertiesTypes([
			'ItemId' => ['Type' => 'int'],
			'ErrorMessage' => ['Type' => 'string'],
		]);
	}

	public function execute()
	{
		$documentId = $this->getDocumentId();
		$documentType = $this->getCreatedDocumentType();

		$fieldValue = $this->Fields;
		if (!is_array($fieldValue))
		{
			$fieldValue = [];
		}

		$documentService = $this->workflow->GetService('DocumentService');
		$resultFields = $this->prepareFieldsValues($documentType, $fieldValue);

		$executionKey = $this->getWorkflowTemplateId();

		$createResult = null;
		self::increaseExecutionDepth($executionKey);
		try
		{
			$createResult = $documentService->createDocument($documentId, $resultFields);
		}
		catch (Exception $e)
		{
			$this->writeToTrackingService($e->getMessage(), 0, CBPTrackingType::Error);
			$this->ErrorMessage = $e->getMessage();
		}

		if ($createResult && is_numeric($createResult))
		{
			$this->ItemId = (int)$createResult;
			$this->fixResult($this->makeResultFromId($this->ItemId));
		}
		elseif ($createResult && is_string($createResult))
		{
			$this->ErrorMessage = $createResult;
		}

		self::resetExecutionDepth($executionKey);

		return CBPActivityExecutionStatus::Closed;
	}

	protected function getCreatedDocumentType(): array
	{
		$createdDocumentType = static::resolveCreatedDocumentType();

		return CBPHelper::isEmptyValue($createdDocumentType) ? $this->getDocumentType() : $createdDocumentType;
	}

	protected static function resolveCreatedDocumentType(): ?array
	{
		return null;
	}

	public static function getDocumentFieldsProperties(DocumentComplexType $targetDocumentType): array
	{
		$createdDocumentType = static::resolveCreatedDocumentType();

		return [
			'Fields' => CBPHelper::isEmptyValue($createdDocumentType)
				? $targetDocumentType
				: new DocumentComplexType(...$createdDocumentType),
		];
	}

	public function makeResultFromId(int $id): ResultDto
	{
		$type = $this->getCreatedDocumentType();
		$documentId = $type;
		$documentId[2] = $id;

		/** @var CBPDocumentService $documentService */
		$documentService = CBPRuntime::GetRuntime()->GetService('DocumentService');
		$documentId = $documentService->normalizeDocumentId($documentId, $type[2]);

		$resultValue = [
			'DOCUMENT_ID' => $documentId,
			'DOCUMENT_TYPE' => $type,
		];

		return new ResultDto(get_class($this), $resultValue);
	}

	protected function reInitialize()
	{
		parent::reInitialize();
		$this->ErrorMessage = null;
		$this->ItemId = 0;
	}

	public static function GetPropertiesDialog(
		$documentType,
		$activityName,
		$arWorkflowTemplate,
		$arWorkflowParameters,
		$arWorkflowVariables,
		$arCurrentValues = null,
		$formName = '',
		$popupWindow = null
	)
	{
		$runtime = CBPRuntime::GetRuntime();

		if (!is_array($arWorkflowParameters))
		{
			$arWorkflowParameters = [];
		}
		if (!is_array($arWorkflowVariables))
		{
			$arWorkflowVariables = [];
		}

		/** @var CBPDocumentService $documentService */
		$documentService = $runtime->GetService('DocumentService');
		$arDocumentFieldsTmp = $documentService->GetDocumentFields($documentType);
		$documentFieldsAliasesMap = CBPDocument::getDocumentFieldsAliasesMap($arDocumentFieldsTmp);

		$arFieldTypes = $documentService->GetDocumentFieldTypes($documentType);

		if (!is_array($arCurrentValues))
		{
			$arCurrentValues = [];

			$arCurrentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
			if (
				is_array($arCurrentActivity['Properties'])
				&& array_key_exists('Fields', $arCurrentActivity['Properties'])
				&& is_array($arCurrentActivity['Properties']['Fields'])
			)
			{
				foreach ($arCurrentActivity['Properties']['Fields'] as $k => $v)
				{
					if (!isset($arDocumentFieldsTmp[$k]) && isset($documentFieldsAliasesMap[$k]))
					{
						$k = $documentFieldsAliasesMap[$k];
					}

					$arCurrentValues[$k] = $v;

					if ($arDocumentFieldsTmp[$k]['BaseType'] == 'user')
					{
						if (!is_array($arCurrentValues[$k]))
						{
							$arCurrentValues[$k] = [$arCurrentValues[$k]];
						}

						$ar = [];
						foreach ($arCurrentValues[$k] as $v)
						{
							if (intval($v) . '!' == $v . '!')
							{
								$v = 'user_' . $v;
							}
							$ar[] = $v;
						}

						$arCurrentValues[$k] = CBPHelper::UsersArrayToString($ar, $arWorkflowTemplate, $documentType);
					}
				}
			}
		}
		else
		{
			foreach (static::getEditableDocumentFields($documentType) as $key => $value)
			{
				$arErrors = [];
				$arCurrentValues[$key] = $documentService->getFieldInputValue(
					$documentType,
					$value,
					$key,
					$arCurrentValues,
					$arErrors
				);
			}
		}

		$arDocumentFields = static::getEditableDocumentFields($documentType);
		$defaultFieldValue = array_key_first($arDocumentFields) ?? '';

		$javascriptFunctions = $documentService->getJSFunctionsForFields(
			$documentType,
			'objFieldsCD',
			$arDocumentFields,
			$arFieldTypes
		);

		return $runtime->ExecuteResourceFile(
			__FILE__,
			'properties_dialog.php',
			[
				'arCurrentValues' => $arCurrentValues,
				'arDocumentFields' => $arDocumentFields,
				'formName' => $formName,
				'defaultFieldValue' => $defaultFieldValue,
				'arFieldTypes' => $arFieldTypes,
				'javascriptFunctions' => $javascriptFunctions,
				'documentType' => $documentType,
				'popupWindow' => &$popupWindow,
			]
		);
	}

	public static function GetPropertiesDialogValues(
		$documentType,
		$activityName,
		&$arWorkflowTemplate,
		&$arWorkflowParameters,
		&$arWorkflowVariables,
		$arCurrentValues,
		&$arErrors
	)
	{
		$arErrors = [];
		$arProperties = ['Fields' => static::parseFieldValues($documentType, (array)$arCurrentValues, $arErrors)];

		if (count($arErrors) > 0)
		{
			return false;
		}

		$arCurrentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
		$arCurrentActivity['Properties'] = $arProperties;

		return true;
	}

	protected static function getEditableDocumentFields(array $documentType): array
	{
		$documentFields = CBPRuntime::getRuntime()->getDocumentService()->getDocumentFields($documentType) ?? [];

		return array_filter($documentFields, static fn(array $field): bool => !empty($field['Editable']));
	}

	protected static function parseFieldValues(
		array $documentType,
		array $currentValues,
		array &$errors,
		?array $documentFields = null,
	): array
	{
		$documentService = CBPRuntime::getRuntime()->getDocumentService();
		$fields = [];

		foreach ($documentFields ?? static::getEditableDocumentFields($documentType) as $fieldKey => $fieldValue)
		{
			$fieldErrors = [];
			$r = $documentService->getFieldInputValue(
				$documentType,
				$fieldValue,
				$fieldKey,
				$currentValues,
				$fieldErrors
			);

			if (is_array($fieldErrors) && !empty($fieldErrors))
			{
				$errors = array_merge($errors, $fieldErrors);
			}

			if ($fieldValue['BaseType'] == 'user')
			{
				if ($r === 'author')
				{
					//HACK: We can't resolve author for new document - setup target user as author.
					$r = '{=Template:TargetUser}';
				}
				elseif (is_array($r))
				{
					$qty = count($r);
					if ($qty == 0)
					{
						$r = null;
					}
					elseif ($qty == 1)
					{
						$r = $r[0];
					}
				}
			}

			if (!empty($fieldValue['Required']) && ($r == null))
			{
				$errors[] = [
					'code' => 'emptyRequiredField',
					'message' => Loc::getMessage('BPCDA_FIELD_REQUIED', ['#FIELD#' => $fieldValue['Name']]) ?? '',
					'parameter' => $fieldKey,
				];
			}

			if ($r != null)
			{
				$fields[$fieldKey] = $r;
			}
		}

		return $fields;
	}

	/**
	 * @return array{fields: array<string, mixed>, errors: list<array{code: string, message: string, parameter?: string}>}
	 */
	protected static function parseTestRunValues(array $documentType, array $formValues): array
	{
		$errors = [];
		$formFields = TestRunService::keepFieldsTheFormCanFill(
			$documentType,
			static::getEditableDocumentFields($documentType),
		);

		foreach ($formFields as $fieldKey => $field)
		{
			$rawValues = \CBPHelper::flatten([
				$formValues[$fieldKey] ?? null,
				$formValues[$fieldKey . '_text'] ?? null,
			]);
			if (!static::areTestRunRawValuesAllowed($rawValues, ($field['BaseType'] ?? null) === 'user'))
			{
				$errors[] = ['code' => 'ErrorValue', 'message' => '', 'parameter' => $fieldKey];
			}
			elseif (($field['BaseType'] ?? null) === 'user' && is_array($formValues[$fieldKey] ?? null))
			{
				$formValues[$fieldKey] = implode(',', \CBPHelper::flatten($formValues[$fieldKey]));
			}
		}

		if (!$errors)
		{
			$fields = static::parseFieldValues($documentType, $formValues, $errors, $formFields);
		}
		if (!$errors)
		{
			$errors = static::ValidateProperties(['Fields' => $fields]);
		}
		if ($errors)
		{
			return ['fields' => [], 'errors' => $errors];
		}

		return ['fields' => static::externalizeFieldValues($documentType, $fields, null), 'errors' => []];
	}

	private static function areTestRunRawValuesAllowed(array $rawValues, bool $isUserField): bool
	{
		foreach ($rawValues as $value)
		{
			if (\CBPHelper::isEmptyValue($value))
			{
				continue;
			}

			if (
				static::isExpression($value)
				|| ($isUserField && !(is_string($value) && preg_match('/^user_\d+$/', $value)))
			)
			{
				return false;
			}
		}

		return true;
	}

	protected function prepareFieldsValues(array $documentType, array $values): array
	{
		$documentId = $this->getDocumentId();

		return static::externalizeFieldValues($documentType, $values, is_array($documentId) ? $documentId : null);
	}

	protected static function externalizeFieldValues(array $documentType, array $values, ?array $documentId): array
	{
		$documentService = CBPRuntime::getRuntime()->getDocumentService();

		$documentFields = $documentService->getDocumentFields($documentType);
		$documentFieldsAliasesMap = CBPDocument::getDocumentFieldsAliasesMap($documentFields);

		$resultFields = [];
		foreach ($values as $key => $value)
		{
			if (!isset($documentFields[$key]) && isset($documentFieldsAliasesMap[$key]))
			{
				$key = $documentFieldsAliasesMap[$key];
			}

			$property = $documentFields[$key] ?? null;

			if ($property && $value)
			{
				$fieldTypeObject = $documentService->getFieldTypeObject($documentType, $property);
				if ($fieldTypeObject)
				{
					if ($documentId !== null)
					{
						$fieldTypeObject->setDocumentId($documentId);
					}
					$fieldTypeObject->setValue($value);
					$value = $fieldTypeObject->externalizeValue(
						\Bitrix\Bizproc\FieldType::VALUE_CONTEXT_DOCUMENT,
						$fieldTypeObject->getValue()
					);
				}
			}

			if (is_null($value))
			{
				$value = '';
			}

			$resultFields[$key] = $value;
		}

		return $resultFields;
	}

	private static function increaseExecutionDepth($key)
	{
		if (!isset(self::$executionDepth[$key]))
		{
			self::$executionDepth[$key] = 0;
		}
		self::$executionDepth[$key]++;

		if (self::$executionDepth[$key] > self::EXECUTION_MAX_DEPTH)
		{
			throw new Exception(Loc::getMessage('BPCDA_RECURSION_ERROR_1'));
		}
	}

	private static function resetExecutionDepth($key)
	{
		self::$executionDepth[$key] = 0;
	}
}
