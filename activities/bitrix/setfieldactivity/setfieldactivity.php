<?php

use Bitrix\Bizproc\Activity\Mixins\ChecksResolvedTargetAccessTrait;
use Bitrix\Bizproc\Activity\Mixins\TargetDocumentResolverTrait;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Public\Activity\Interface\DocumentFieldsPropertyProvider;
use Bitrix\Bizproc\Public\Entity\Document\DocumentComplexType;

use Bitrix\Main\Loader;
use Bitrix\Bizproc\Integration\AiAssistant\ActivityAiPropertyConverter;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

use Bitrix\Crm\Integration\Analytics\Dictionary;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

/** @property-write string|null ErrorMessage */
class CBPSetFieldActivity extends CBPActivity implements
	IBPActivityExternalEventListener,
	DocumentFieldsPropertyProvider
{
	use TargetDocumentResolverTrait;
	use ChecksResolvedTargetAccessTrait;

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = [
			'Title' => '',
			'FieldValue' => null,
			'MergeMultipleFields' => 'N',
			'ModifiedBy' => null,
			//return
			'ErrorMessage' => null,
		];

		$this->setPropertiesTypes([
			'ErrorMessage' => ['Type' => 'string'],
		]);
	}

	public function execute()
	{
		$documentId = $this->resolveTargetDocumentId();
		if (!$this->canUpdateResolvedTarget($documentId))
		{
			$this->logResolvedTargetAccessDenied();

			return CBPActivityExecutionStatus::Closed;
		}

		$documentType = $this->resolveTargetDocumentType($documentId);

		$fieldValue = $this->FieldValue;

		if (!is_array($fieldValue) || count($fieldValue) <= 0)
		{
			return CBPActivityExecutionStatus::Closed;
		}

		$documentService = $this->workflow->GetService('DocumentService');

		if ($documentService->IsDocumentLocked($documentId, $this->getWorkflowInstanceId()))
		{
			$this->workflow->addEventHandler($this->name, $this);
			$documentService->SubscribeOnUnlockDocument($documentId, $this->getWorkflowInstanceId(), $this->name);

			return CBPActivityExecutionStatus::Executing;
		}

		$resultFields = $this->prepareFieldsValues($documentId, $documentType, $fieldValue);

		try
		{
			if ($this->workflow->isDebug())
			{
				$this->writeDebugInfo($this->getDebugInfo($resultFields));
			}

			$updateResult = $documentService->UpdateDocument(
				$documentId,
				$resultFields,
				$this->getModifiedByOrStarter(),
			);

			if (!$this->trackUpdateRefusal($updateResult))
			{
				$this->sendEditAnalytics($documentType);
			}
		}
		catch (Exception $e)
		{
			$this->writeToTrackingService($e->getMessage(), 0, CBPTrackingType::Error);
			$this->ErrorMessage = $e->getMessage();
		}

		return CBPActivityExecutionStatus::Closed;
	}

	protected function sendEditAnalytics(array $documentType): void
	{
		if (
			Loader::includeModule('crm')
			&& method_exists(CCrmBizProcHelper::class, 'sendOperationsAnalytics')
		)
		{
			\CCrmBizProcHelper::sendOperationsAnalytics(
				Dictionary::EVENT_ENTITY_EDIT,
				$this,
				$documentType[2] ?? '',
			);
		}
	}

	/**
	 * Reports a refusal returned by UpdateDocument (a non-empty string or a failed Result with error texts).
	 *
	 * @return bool true if a refusal was reported
	 */
	private function trackUpdateRefusal(mixed $updateResult): bool
	{
		$errorText = $this->extractUpdateRefusalText($updateResult);
		if ($errorText === '')
		{
			return false;
		}

		$this->writeToTrackingService($errorText, 0, CBPTrackingType::Error);
		$this->ErrorMessage = $errorText;

		return true;
	}

	private function extractUpdateRefusalText(mixed $updateResult): string
	{
		if (is_string($updateResult))
		{
			return $updateResult;
		}

		if ($updateResult instanceof Result && !$updateResult->isSuccess())
		{
			$messages = array_filter(
				$updateResult->getErrorMessages(),
				static fn($message) => (string)$message !== '',
			);

			return implode('; ', $messages);
		}

		return '';
	}

	protected function getResolvedTargetAccessActorId(): int
	{
		$modifiedBy = (int)CBPHelper::ExtractUsers(
			$this->ModifiedBy,
			$this->getRootActivity()->getDocumentId(),
			true,
		);

		return $modifiedBy > 0 ? $modifiedBy : $this->getRootStartedByUserId();
	}

	protected function reInitialize()
	{
		parent::reInitialize();
		$this->ErrorMessage = null;
	}

	protected function prepareFieldsValues(
		array $documentId,
		array $documentType,
		array $fields,
		$mergeValues = null
	): array
	{
		if (!is_bool($mergeValues))
		{
			$mergeValues = ($this->MergeMultipleFields === 'Y');
		}

		$resultFields = [];

		$documentService = $this->workflow->GetService('DocumentService');
		$documentFields = $documentService->GetDocumentFields($documentType);
		$documentFieldsAliasesMap = CBPDocument::getDocumentFieldsAliasesMap($documentFields);
		$document = $documentService->getDocument($documentId, $documentType, array_keys($fields));

		foreach ($fields as $key => $value)
		{
			$key = $this->resolveFieldKey($key, $documentFields, $documentFieldsAliasesMap);

			$property = $documentFields[$key] ?? null;
			if ($property && ($value || $mergeValues))
			{
				$fieldTypeObject = $documentService->getFieldTypeObject($documentType, $property);
				if ($fieldTypeObject)
				{
					$fieldTypeObject->setDocumentId($documentId);

					if ($mergeValues && $fieldTypeObject->isMultiple())
					{
						$baseValue = $document[$key] ?? [];
						$value = $fieldTypeObject->mergeValue($baseValue, $value);
					}

					if ($value)
					{
						$fieldTypeObject->setValue($value);
						$value = $fieldTypeObject->externalizeValue(
							FieldType::VALUE_CONTEXT_DOCUMENT,
							$fieldTypeObject->getValue()
						);
					}
				}
			}

			$resultFields[$key] = $value ?? '';
		}

		return $resultFields;
	}

	protected function resolveFieldKey(string $key, array $documentFields, array $documentFieldsAliasesMap): string
	{
		if (!isset($documentFields[$key]) && isset($documentFieldsAliasesMap[$key]))
		{
			$key = $documentFieldsAliasesMap[$key];
		}

		return $key;
	}

	public function OnExternalEvent($arEventParameters = [])
	{
		if ($this->executionStatus != CBPActivityExecutionStatus::Closed)
		{
			$documentId = $this->resolveTargetDocumentId();

			$documentService = $this->workflow->GetService('DocumentService');
			if ($documentService->IsDocumentLocked($documentId, $this->getWorkflowInstanceId()))
			{
				return;
			}

			$fieldValue = $this->FieldValue;
			if (is_array($fieldValue) && count($fieldValue) > 0)
			{
				if ($this->canUpdateResolvedTarget($documentId))
				{
					$resultFields = $this->prepareFieldsValues(
						$documentId,
						$this->resolveTargetDocumentType($documentId),
						$fieldValue,
					);
					$updateResult = $documentService->UpdateDocument(
						$documentId,
						$resultFields,
						$this->getModifiedByOrStarter(),
					);
					$this->trackUpdateRefusal($updateResult);
				}
				else
				{
					$this->logResolvedTargetAccessDenied();
				}
			}

			$documentService->UnsubscribeOnUnlockDocument($documentId, $this->getWorkflowInstanceId(), $this->name);
			$this->workflow->removeEventHandler($this->name, $this);
			$this->workflow->CloseActivity($this);
		}
	}

	protected static function resolveUpdatedDocumentType(): ?array
	{
		return null;
	}

	public static function getDocumentFieldsProperties(DocumentComplexType $targetDocumentType): array
	{
		$updatedDocumentType = static::resolveUpdatedDocumentType();

		return [
			'FieldValue' => CBPHelper::isEmptyValue($updatedDocumentType)
				? $targetDocumentType
				: new DocumentComplexType(...$updatedDocumentType),
		];
	}

	public static function validateProperties($arTestProperties = [], CBPWorkflowTemplateUser $user = null)
	{
		$arErrors = [];

		if (
			!is_array($arTestProperties)
			|| !array_key_exists('FieldValue', $arTestProperties)
			|| !is_array($arTestProperties['FieldValue'])
			|| count($arTestProperties['FieldValue']) <= 0
		)
		{
			$arErrors[] = [
				'code' => 'NotExist',
				'parameter' => 'FieldValue',
				'message' => Loc::getMessage('BPSFA_EMPTY_FIELDS')
			];
		}

		return array_merge($arErrors, parent::validateProperties($arTestProperties, $user));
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

		$documentService = $runtime->GetService('DocumentService');
		$arDocumentFieldsTmp = $documentService->GetDocumentFields($documentType);
		$documentFieldsAliasesMap = CBPDocument::getDocumentFieldsAliasesMap($arDocumentFieldsTmp);

		$arFieldTypes = $documentService->GetDocumentFieldTypes($documentType);
		unset($arFieldTypes[FieldType::INTERNALSELECT]);
		$modifiedBy = null;

		if (!is_array($arCurrentValues))
		{
			$arCurrentValues = [];

			$arCurrentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
			if (
				is_array($arCurrentActivity['Properties'])
				&& array_key_exists('FieldValue', $arCurrentActivity['Properties'])
				&& is_array($arCurrentActivity['Properties']['FieldValue'])
			)
			{
				foreach ($arCurrentActivity['Properties']['FieldValue'] as $k => $v)
				{
					if (!isset($arDocumentFieldsTmp[$k]) && isset($documentFieldsAliasesMap[$k]))
					{
						$k = $documentFieldsAliasesMap[$k];
					}

					$arCurrentValues[$k] = $v;
				}
			}

			if (isset($arCurrentActivity['Properties']['ModifiedBy']))
			{
				$modifiedBy = $arCurrentActivity['Properties']['ModifiedBy'];
			}
			if (isset($arCurrentActivity['Properties']['MergeMultipleFields']))
			{
				$arCurrentValues['merge_multiple_fields'] = $arCurrentActivity['Properties']['MergeMultipleFields'];
			}
		}
		else
		{
			$arErrors = [];
			foreach ($arCurrentValues as $key => $fieldKey)
			{
				if ($key === 'modified_by')
				{
					$modifiedBy = CBPHelper::UsersStringToArray($fieldKey, $documentType, $arErrors);

					continue;
				}

				if (mb_strpos($key, 'document_field_') !== 0)
				{
					continue;
				}

				if (!isset($arDocumentFieldsTmp[$fieldKey]) || !$arDocumentFieldsTmp[$fieldKey]['Editable'])
				{
					continue;
				}

				$r = $documentService->GetFieldInputValue(
					$documentType,
					$arDocumentFieldsTmp[$fieldKey],
					$fieldKey,
					$arCurrentValues,
					$arErrors
				);

				$arCurrentValues[$fieldKey] = $r;
			}
		}

		$arDocumentFields = [];
		$defaultFieldValue = '';
		foreach ($arDocumentFieldsTmp as $key => $value)
		{
			if (empty($value['Editable']))
			{
				continue;
			}

			$arDocumentFields[$key] = $value;
			if ($defaultFieldValue == '')
			{
				$defaultFieldValue = $key;
			}
		}

		$dialog = new \Bitrix\Bizproc\Activity\PropertiesDialog(
			__FILE__,
			[
				'documentType' => $documentType,
				'activityName' => $activityName,
				'workflowTemplate' => $arWorkflowTemplate,
				'workflowParameters' => $arWorkflowParameters,
				'workflowVariables' => $arWorkflowVariables,
				'currentValues' => $arCurrentValues,
				'formName' => $formName,
			],
		);

		$isNodeWorkflow = ($arWorkflowTemplate[0]['Type'] ?? null) === 'NodeWorkflowActivity';
		if ($isNodeWorkflow)
		{
			$dialog->setDialogFileName('node_properties_dialog.php');
		}

		$dialog->setMap(static::getPropertiesMap($documentType));

		$dialog->setRuntimeData([
			'arCurrentValues' => $arCurrentValues,
			'arDocumentFields' => $arDocumentFields,
			'formName' => $formName,
			'defaultFieldValue' => $defaultFieldValue,
			'arFieldTypes' => $arFieldTypes,
			'javascriptFunctions' => $documentService->GetJSFunctionsForFields(
				$documentType,
				'objFields',
				$arDocumentFields,
				$arFieldTypes
			),
			'canSetModifiedBy' => $documentService->isFeatureEnabled(
				$documentType,
				CBPDocumentService::FEATURE_SET_MODIFIED_BY
			),
			'modifiedBy' => $modifiedBy,
			'modifiedByString' => CBPHelper::UsersArrayToString($modifiedBy, $arWorkflowTemplate, $documentType),
			'documentType' => $documentType,
			'popupWindow' => &$popupWindow,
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
		&$errors
	)
	{
		$errors = [];
		$runtime = CBPRuntime::GetRuntime();
		$properties = ['FieldValue' => []];

		/** @var CBPDocumentService $documentService */
		$documentService = $runtime->GetService('DocumentService');

		$arNewFieldsMap = [];
		if (array_key_exists('new_field_name', $arCurrentValues) && is_array($arCurrentValues['new_field_name']))
		{
			$arNewFieldKeys = array_keys($arCurrentValues['new_field_name']);
			foreach ($arNewFieldKeys as $k)
			{
				$code = trim($arCurrentValues['new_field_code'][$k]);

				$arFieldsTmp = [
					'name' => $arCurrentValues['new_field_name'][$k],
					'code' => $code,
					'type' => $arCurrentValues['new_field_type'][$k],
					'multiple' => $arCurrentValues['new_field_mult'][$k],
					'required' => $arCurrentValues['new_field_req'][$k],
					'options' => $arCurrentValues['new_field_options'][$k] ?? null,
				];

				try
				{
					$newCode = $documentService->AddDocumentField($documentType, $arFieldsTmp);
				}
				catch (\Bitrix\Main\SystemException $exception)
				{
					$errors[] = [
						'code' => $exception->getCode(),
						'parameter' => $code,
						'message' => $exception->getMessage(),
					];

					return false;
				}

				if (!is_string($newCode) || $newCode === '')
				{
					$error = $documentService->getLastAddDocumentFieldError();
					if (is_string($error) && $error !== '')
					{
						$errors[] = [
							'code' => 0,
							'parameter' => $code,
							'message' => $error,
						];

						return false;
					}

					continue;
				}

				$property = FieldType::normalizeProperty($arFieldsTmp);
				$property['Code'] = $newCode;
				$property['Name'] = $arFieldsTmp['name'];
				$arNewFieldsMap[$code] = $property;
			}
		}

		$arDocumentFields = $documentService->GetDocumentFields($documentType);

		foreach ($arCurrentValues as $key => $value)
		{
			if (mb_strpos($key, 'document_field_') !== 0)
			{
				continue;
			}

			$dialogFieldKey = (string)$value;
			$property = static::resolveDialogFieldProperty($dialogFieldKey, $arDocumentFields, $arNewFieldsMap);
			if ($property === null)
			{
				continue;
			}

			$fieldKey = $property['Code'];

			$r = $documentService->GetFieldInputValue(
				$documentType,
				$property,
				$dialogFieldKey,
				$arCurrentValues,
				$errors
			);

			if (count($errors) > 0)
			{
				return false;
			}

			if (CBPHelper::getBool($property['Required'] ?? null) && CBPHelper::isEmptyValue($r))
			{
				$errors[] = [
					'code' => 'NotExist',
					'parameter' => $fieldKey,
					'message' => Loc::getMessage('BPSFA_ARGUMENT_NULL', ['#PARAM#' => $property['Name']])
				];

				return false;
			}

			$properties['FieldValue'][$fieldKey] = $r;
		}

		if (isset($arCurrentValues['modified_by']))
		{
			$properties['ModifiedBy'] = CBPHelper::UsersStringToArray(
				$arCurrentValues['modified_by'],
				$documentType,
				$errors
			);

			if (count($errors) > 0)
			{
				return false;
			}
		}

		if (isset($arCurrentValues['merge_multiple_fields']))
		{
			$properties['MergeMultipleFields'] = $arCurrentValues['merge_multiple_fields'] === 'Y' ? 'Y' : 'N';
		}

		$errors = self::validateProperties(
			$properties,
			new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser)
		);
		if (count($errors) > 0)
		{
			return false;
		}

		$currentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
		$currentActivity['Properties'] = $properties;

		return true;
	}

	protected static function resolveDialogFieldProperty(
		string $dialogFieldKey,
		array $documentFields,
		array $newFieldsMap
	): ?array
	{
		if (array_key_exists($dialogFieldKey, $newFieldsMap))
		{
			$property = $newFieldsMap[$dialogFieldKey];
			$fieldKey = $property['Code'] ?? null;
			if (!is_string($fieldKey) || $fieldKey === '')
			{
				return null;
			}

			if (isset($documentFields[$fieldKey]) && !$documentFields[$fieldKey]['Editable'])
			{
				return null;
			}

			return $property;
		}

		if (!isset($documentFields[$dialogFieldKey]) || !$documentFields[$dialogFieldKey]['Editable'])
		{
			return null;
		}

		$property = $documentFields[$dialogFieldKey];
		$property['Code'] = $dialogFieldKey;

		return $property;
	}

	public function collectUsages()
	{
		$usages = parent::collectUsages();
		if (is_array($this->arProperties['FieldValue']))
		{
			foreach (array_keys($this->arProperties['FieldValue']) as $v)
			{
				$usages[] = $this->getObjectSourceType('Document', $v);
			}
		}

		return $usages;
	}

	protected static function getPropertiesMap(array $documentType, array $context = []): array
	{
		return [
			'MergeMultipleFields' => [
				'Name' => Loc::getMessage('BPSFA_MERGE_MULTIPLE'),
				'FieldName' => 'merge_multiple_fields',
				'Type' => 'bool',
				ActivityAiPropertyConverter::PROPERTY_FIELD_AI_DESCRIPTION => 'Y/N is need merge multiple values in field instead of rewrite',
			]
		];
	}

	protected function getDebugInfo(array $values = [], array $map = []): array
	{
		if (count($map) <= 0)
		{
			$documentService = $this->workflow->GetService('DocumentService');
			$map = $documentService->GetDocumentFields($this->getDocumentType());
		}

		foreach ($map as $key => $property)
		{
			if (!array_key_exists($key, $values))
			{
				unset($map[$key]);
			}
		}
		$map = array_merge($map, static::getPropertiesMap($this->getDocumentType()));
		$map['ModifiedBy'] = [
			'Name' => Loc::getMessage('BPSFA_MODIFIED_BY'),
			'Type' => 'user',
		];

		return parent::getDebugInfo($values, $map);
	}
}
