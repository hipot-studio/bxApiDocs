<?php

namespace Bitrix\Crm\Integration\BizProc\Document;

use Bitrix\Bizproc\FieldType;
use Bitrix\Crm;
use Bitrix\Crm\Automation\Helper;
use Bitrix\Crm\Category\Entity\Category;
use Bitrix\Crm\Integration\BizProc\Starter\CrmStarter;
use Bitrix\Crm\Integration\BizProc\Starter\Dto\DocumentDto;
use Bitrix\Crm\Integration\BizProc\Starter\Dto\RunDataDto;
use Bitrix\Crm\Integration\Intranet\CustomSectionProvider;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Context;
use Bitrix\Crm\Service\Operation;
use Bitrix\Crm\Service\Operation\Action\SaveTrackingSource;
use Bitrix\Crm\Service\Operation\Add;
use Bitrix\Crm\Service\Operation\Update;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyRowConcealment;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ArgumentNullException;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Objectify\Values;
use Bitrix\Main\Result;

if (!Loader::includeModule('bizproc'))
{
	return;
}

class Item extends \CCrmDocument implements \IBPWorkflowDocument
{
	public const CONVERT_TO_BP = 0;
	public const CONVERT_TO_DOCUMENT = 1;

	public static function getDocumentTypeName($documentType)
	{
		if (is_string($documentType))
		{
			$typeId = \CCrmOwnerType::ResolveID($documentType);
			$factory = Container::getInstance()->getFactory($typeId);

			return isset($factory) ? $factory->getEntityDescription() : null;
		}

		return null;
	}

	public static function GetDocumentAdminPage($documentId)
	{
		$documentInfo = static::GetDocumentInfo($documentId);

		return Container::getInstance()->getRouter()->getItemDetailUrl($documentInfo['TYPE_ID'], $documentInfo['ID']);
	}

	public static function GetUserFields(Crm\Service\Factory $factory, $langId = false)
	{
		return Application::getUserTypeManager()->GetUserFields($factory->getUserFieldEntityId(), 0, $langId);
	}

	public static function CanUserOperateDocumentType($operation, $userId, $documentType, $arParameters = [])
	{
		$entityTypeId = static::GetDocumentInfo($documentType)['TYPE_ID'];

		$factory = Container::getInstance()->getFactory($entityTypeId);
		if (
			$operation != \CBPCanUserOperateOperation::CreateWorkflow
			&& isset($factory)
			&& $factory->isCategoriesSupported()
			&& !isset($arParameters['DocumentCategoryId'])
			&& (
				$operation != \CBPCanUserOperateOperation::CreateAutomation
				|| !array_key_exists('DocumentStatus', $arParameters)
			)
		)
		{
			$arParameters['DocumentCategoryId'] = $factory->createDefaultCategoryIfNotExist()->getId();;
		}

		return parent::CanUserOperateDocumentType(
			$operation,
			$userId,
			$documentType,
			$arParameters
		);
	}

	public static function addProductRows(string $documentId, array $productRows): Result
	{
		$documentInfo = static::GetDocumentInfo($documentId);
		$result = new Result();

		if (!$documentInfo)
		{
			$result->addError(new Error('Invalid document type'));
		}
		else
		{
			$factory = Container::getInstance()->getFactory($documentInfo['TYPE_ID']);
			$item = isset($factory) ? $factory->getItem($documentInfo['ID']) : null;
		}

		if (!isset($factory, $item))
		{
			$errorMessage = Loc::getMessage('CRM_ENTITY_EXISTENCE_ERROR', ['#DOCUMENT_ID#' => $documentId]);
			$result->addError(new Error($errorMessage));
		}
		elseif (!$factory->isLinkWithProductsEnabled())
		{
			$result->addError(new Error(Loc::getMessage('CRM_BP_DOCUMENT_ITEM_LINK_WIH_PRODUCTS_DISABLED_ERROR')));
		}

		if ($result->isSuccess())
		{
			foreach ($productRows as $row)
			{
				$addResult = $item->addToProductRows($row);
				if (!$addResult->isSuccess())
				{
					$result->addErrors($addResult->getErrors());
				}
			}

			if ($result->isSuccess())
			{
				$operation = $factory->getUpdateOperation($item, static::getContext());
				$result = static::launchOperation($operation);
			}
		}

		return $result;
	}

	public static function setProductRows(string $documentId, array $productRows): Result
	{
		$documentInfo = static::GetDocumentInfo($documentId);
		$result = new Result();

		if (!$documentInfo)
		{
			$result->addError(new Error('Invalid document id'));
		}
		else
		{
			$factory = Container::getInstance()->getFactory($documentInfo['TYPE_ID']);
			$item = isset($factory) ? $factory->getItem($documentInfo['ID']) : null;
		}

		if (!isset($factory, $item))
		{
			$errorMessage = Loc::getMessage('CRM_ENTITY_EXISTENCE_ERROR', ['#DOCUMENT_ID#' => $documentId]);
			$result->addError(new Error($errorMessage));
		}
		elseif (!$factory->isLinkWithProductsEnabled())
		{
			$result->addError(new Error(Loc::getMessage('CRM_BP_DOCUMENT_ITEM_LINK_WIH_PRODUCTS_DISABLED_ERROR')));
		}

		if (isset($factory, $item))
		{
			$result = $item->setProductRows($productRows);
		}
		else
		{
			$errorMessage = Loc::getMessage('CRM_ENTITY_EXISTENCE_ERROR', ['#DOCUMENT_ID#' => $documentId]);
			$result->addError(new Error($errorMessage));
		}

		if (isset($factory, $item) && $result->isSuccess())
		{
			$result = static::launchOperation($factory->getUpdateOperation($item));
		}

		return $result;
	}

	public static function CreateDocument($parentDocumentId, $fields)
	{
		return self::addItem($parentDocumentId, $fields, false);
	}

	/**
	 * @return int|string|false the id of the added item or the message of the refusal
	 */
	private static function addItem($parentDocumentId, $fields, bool $checkAccess)
	{
		$entityTypeId = static::GetDocumentInfo($parentDocumentId)['TYPE_ID'];

		$factory = Container::getInstance()->getFactory($entityTypeId);
		$newItem = $factory->createItem([]);
		$saveTrackingSource = self::extractTrackingSource($factory, $fields, true);

		$fieldsCaster = new Crm\Automation\Fields\ItemFieldsCaster($newItem, static::getEntityFields($entityTypeId));
		$compatibleFields = $fieldsCaster->externalize($fields);

		$userId = $compatibleFields[$factory->getEntityFieldNameByMap(Crm\Item::FIELD_NAME_CREATED_BY)] ?? 0;
		$newItem->setFromCompatibleData($compatibleFields);
		$addOperation = $factory->getAddOperation($newItem, static::getContext($userId));

		$result = $checkAccess ? $addOperation->checkAccess() : new Result();
		if ($checkAccess && $result->isSuccess())
		{
			$result = $addOperation->processFieldsWithPermissions();
		}
		if ($result->isSuccess())
		{
			$result = static::launchOperation($addOperation, $saveTrackingSource);
		}
		$errorMessages = $result->getErrorMessages();

		return $result->isSuccess() ? $result->getId() : end($errorMessages);
	}

	/**
	 * @throws \Exception the item was not added
	 */
	public static function createTestDocument(string $documentType, array $fields, int $createdById): string
	{
		$entityTypeId = static::GetDocumentInfo($documentType)['TYPE_ID'];
		$createdByFieldId = Container::getInstance()->getFactory($entityTypeId)
			?->getEntityFieldNameByMap(Crm\Item::FIELD_NAME_CREATED_BY)
		;

		$id = self::addItem($documentType, [...$fields, $createdByFieldId => 'user_' . $createdById], true);
		if (!is_int($id))
		{
			throw new \Exception((string)$id);
		}

		return \CCrmOwnerType::ResolveName($entityTypeId) . '_' . $id;
	}

	public static function UpdateDocument($documentId, $fields, $modifiedBy = null)
	{
		$documentInfo = static::GetDocumentInfo($documentId);
		if (!$documentInfo)
		{
			throw new ArgumentNullException('documentId');
		}
		if (!is_int($modifiedBy))
		{
			$modifiedBy = 0;
		}
		[$entityTypeId, $entityId] = [$documentInfo['TYPE_ID'], $documentInfo['ID']];

		$factory = Container::getInstance()->getFactory($entityTypeId);
		$item = isset($factory) ? $factory->getItem($entityId) : null;

		if (is_null($item))
		{
			$errorMessage = Loc::getMessage('CRM_ENTITY_EXISTENCE_ERROR', ['#DOCUMENT_ID#', $documentId]);
			throw new ArgumentException($errorMessage);
		}

		$saveTrackingSource = self::extractTrackingSource($factory, $fields, false);
		$fieldCaster = new Crm\Automation\Fields\ItemFieldsCaster($item, static::getEntityFields($entityTypeId));
		$item->setFromCompatibleData($fieldCaster->externalize($fields));

		$updateOperation = $factory->getUpdateOperation($item, static::getContext($modifiedBy));

		$result = static::launchOperation($updateOperation, $saveTrackingSource);
		$errorMessages = $result->getErrorMessages();

		return $result->isSuccess() ?: end($errorMessages);
	}

	protected static function isUserField(string $fieldId): bool
	{
		return mb_substr($fieldId, 0, 3) === 'UF_';
	}

	public static function DeleteDocument($documentId)
	{
		$documentInfo = static::GetDocumentInfo($documentId);
		[$entityTypeId, $entityId] = [$documentInfo['TYPE_ID'], $documentInfo['ID']];

		$factory = Container::getInstance()->getFactory($entityTypeId);
		$item = isset($factory) ? $factory->getItem($entityId) : null;

		if (is_null($item))
		{
			$errorMessage = Loc::getMessage('CRM_ENTITY_EXISTENCE_ERROR', ['#DOCUMENT_ID#', $documentId]);
			throw new ArgumentException($errorMessage);
		}

		$deleteOperation = $factory->getDeleteOperation($item, static::getContext());

		return static::launchOperation($deleteOperation->disableBizProc());
	}

	/**
	 * Takes the source and the TRACKING.* fields out of the fields of the item: the TRACKING.* fields are never
	 * written, the source is written by the returned action after the item.
	 *
	 * @param array $fields Fields of the document; the source and the TRACKING.* keys are removed.
	 * @param bool $isNew Creation: an empty source writes nothing. Update: a present key writes, an empty value
	 * clears the source.
	 */
	private static function extractTrackingSource(
		Crm\Service\Factory $factory,
		array &$fields,
		bool $isNew,
	): ?SaveTrackingSource
	{
		$hasSource = array_key_exists('TRACKING_SOURCE_ID', $fields);
		$sourceId = $fields['TRACKING_SOURCE_ID'] ?? null;
		unset($fields['TRACKING_SOURCE_ID']);
		$fields = TrackingFields::removeFrom($fields);

		if (!$hasSource || !$factory->isCrmTrackingEnabled() || ($isNew && empty($sourceId)))
		{
			return null;
		}

		return new SaveTrackingSource($sourceId);
	}

	protected static function launchOperation(
		Operation $operation,
		?SaveTrackingSource $saveTrackingSource = null,
	): Result
	{
		$dbConnection = Application::getConnection();
		if (static::shouldUseTransaction())
		{
			$dbConnection->startTransaction();
		}

		$isBizProcEnabled = $operation->isBizProcEnabled();
		$isInnerDocumentOperation = $operation instanceof Add || $operation instanceof Update;

		// BizProc is disabled because it will be launched differently further
		$operation->disableBizProc()->disableCheckFields()->disableCheckAccess();
		if ($saveTrackingSource)
		{
			// a changed item gets the source after the save, before its robots
			$operation->addAction(Operation::ACTION_AFTER_SAVE, $saveTrackingSource);
		}
		$operationResult = $operation->launch();

		// an unchanged item is not saved and runs no after-save actions
		if ($saveTrackingSource && $operationResult->isSuccess() && !$saveTrackingSource->isProcessed())
		{
			$saveTrackingSource->process($operation->getItem());
		}

		if ($isBizProcEnabled && $isInnerDocumentOperation && $operationResult->isSuccess())
		{
			try
			{
				$starter = new CrmStarter(new DocumentDto(
					$operation->getItem()->getEntityTypeId(),
					$operation->getItem()->getId()
				));
				$starter->setContextModuleId('bizproc');
				$runData = static::prepareStarterRunData($operation);

				$starterResult = $operation instanceof Add
					? $starter->runOnInnerDocumentAdd($runData, runAutomation: false)
					: $starter->runOnInnerDocumentUpdate($runData, runAutomation: false)
				;

				$operationResult->addErrors($starterResult->getErrors());
			}
			catch (ArgumentException $exception)
			{
				$operationResult->addError(new Error($exception->getMessage()));
			}
		}

		if (static::shouldUseTransaction())
		{
			$operationResult->isSuccess() ? $dbConnection->commitTransaction() : $dbConnection->rollbackTransaction();
		}

		return $operationResult;
	}

	protected static function prepareStarterRunData(Operation $operation): RunDataDto
	{
		$context = $operation->getContext();
		$scope = '';
		if ($context->getScope() === Context::SCOPE_AUTOMATION)
		{
			$scope = CrmStarter::AUTOMATION_SCOPE;
		}
		elseif ($context->getScope() === Context::SCOPE_REST)
		{
			$scope = CrmStarter::REST_SCOPE;
		}

		$actualFields = null;
		$previousFields = null;
		$itemBeforeSave = $operation->getItemBeforeSave();
		if ($itemBeforeSave)
		{
			$entityTypeId = $itemBeforeSave->getEntityTypeId();
			$actualFields = Helper::prepareCompatibleData(
				$entityTypeId,
				$itemBeforeSave->getCompatibleData(Values::CURRENT)
			);

			if ($operation instanceof Update)
			{
				$previousFields = Helper::prepareCompatibleData(
					$entityTypeId,
					$itemBeforeSave->getCompatibleData(Values::ACTUAL)
				);
			}
		}

		return new RunDataDto(
			actualFields: $actualFields,
			previousFields: $previousFields,
			userId: $context->getScope() === Context::SCOPE_AUTOMATION ? 0 : $context->getUserId(),
			scope: $scope,
			categoryId: $operation->getItem()->isCategoriesSupported() ? $operation->getItem()->getCategoryId() : null,
		);
	}

	protected static function getContext(int $userId = 0): Crm\Service\Context
	{
		$context = clone Container::getInstance()->getContext();
		$context->setUserId($userId);
		$context->setScope(Crm\Service\Context::SCOPE_AUTOMATION);

		return $context;
	}

	public static function getDocumentName($documentId)
	{
		$documentInfo = static::GetDocumentInfo($documentId);

		$factory = Container::getInstance()->getFactory($documentInfo['TYPE_ID']);
		$item = isset($factory) ? $factory->getItem($documentInfo['ID']) : null;

		// The name of a document is kept by the workflows and shown to their participants.
		return isset($item) ? (string)LegacyRowConcealment::forNoReader(static fn () => $item->getHeading()) : '';
	}

	public static function normalizeDocumentId($documentId, string $docType = null)
	{
		if ($docType && is_numeric($documentId))
		{
			$documentId = $docType . '_' . $documentId;
		}

		$documentInfo = static::GetDocumentInfo($documentId);

		return parent::normalizeDocumentIdInternal(
			$documentId,
			$documentInfo['TYPE'],
			$documentInfo['TYPE_ID']
		);
	}

	public static function createAutomationTarget($documentType, string|int|null $documentId = null)
	{
		$typeId = static::GetDocumentInfo($documentType)['TYPE_ID'];

		if (is_string($documentId))
		{
			[$entityTypeId, $entityId] = \CCrmBizProcHelper::resolveEntityIdByDocumentId($documentId);
			if ($entityId > 0 && $entityTypeId === $typeId)
			{
				return \Bitrix\Crm\Automation\Factory::getTarget($typeId, $entityId);
			}
		}

		return Crm\Automation\Factory::createTarget($typeId);
	}

	public static function GetDocumentFields($documentType)
	{
		$entityTypeId = static::GetDocumentInfo($documentType)['TYPE_ID'];

		return static::getEntityFields($entityTypeId);
	}

	public static function prepareCompatibleData(array $compatibleData): array
	{
		return Crm\Automation\Fields\ItemFieldsCaster::internalizeFieldsIds($compatibleData);
	}

	public static function getEntityFields($entityTypeId)
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if (is_null($factory))
		{
			throw new \CBPArgumentException(Loc::getMessage('CRM_BP_DOCUMENT_ITEM_ENTITY_TYPE_ERROR'));
		}
		$entityFields = static::getVirtualFields();

		foreach ($factory->getFieldsInfo() as $fieldId => $field)
		{
			if (!isset($field['TYPE']))
			{
				continue;
			}
			$fieldId = $factory->getEntityFieldNameByMap($fieldId);

			$editable =
				!\CCrmFieldInfoAttr::isFieldHasAttribute($field, \CCrmFieldInfoAttr::ReadOnly)
				&& !\CCrmFieldInfoAttr::isFieldHasAttribute($field, \CCrmFieldInfoAttr::Immutable)
				&& static::isEditableField($field)
			;

			$required = \CCrmFieldInfoAttr::isFieldHasAttribute($field, \CCrmFieldInfoAttr::Required);
			$multiple = \CCrmFieldInfoAttr::isFieldHasAttribute($field, \CCrmFieldInfoAttr::Multiple);

			$singleEntityField = [
				'Name' => static::getFieldName($factory, $fieldId),
				'Type' => static::resolveBPType($field['TYPE']),
				'Options' => static::getFieldOptions($field, $factory),
				'Settings' => static::getFieldSettings($field, $factory),
				'Editable' => $editable,
				'Required' => $required,
				'Multiple' => $multiple,
			];

			if (
				$field['TYPE'] === Crm\Field::TYPE_TEXT
				&& isset($field['VALUE_TYPE'])
				&& in_array($field['VALUE_TYPE'], [Crm\Field::VALUE_TYPE_HTML, Crm\Field::VALUE_TYPE_BB], true)
			)
			{
				$singleEntityField['ValueContentType'] = $field['VALUE_TYPE'];
			}

			$entityFields[static::convertFieldId($fieldId)] = $singleEntityField;
		}
		static::fitEntityFieldsToInterface($entityFields);

		$entityFields += array_merge(
			static::getAssignedByFields(),
			static::getCommunicationFields(),
			static::getBadgeFields(),
			static::getUserFieldsMap($factory),
			self::getTrackingFields($factory),
			static::getUtmFields(),
			static::getSiteFormFields($factory->getEntityTypeId()),
		);

		return $entityFields;
	}

	/**
	 * The source and the TRACKING.* fields, declared only for a type with the end-to-end analytics.
	 */
	private static function getTrackingFields(Crm\Service\Factory $factory): array
	{
		if (!$factory->isCrmTrackingEnabled())
		{
			return [];
		}

		return [
			'TRACKING_SOURCE_ID' => [
				'Name' => Crm\Tracking\UI\Details::getFieldCaption('TRACKING_SOURCE_ID'),
				'Type' => 'select',
				'Options' => array_column(Crm\Tracking\Provider::getActualSources(), 'NAME', 'ID'),
				'Filterable' => true,
				'Editable' => true,
				'Required' => false,
			],
		] + TrackingFields::getFields();
	}

	/**
	 * Descriptions of the parent entity fields of $entityTypeId in the format of
	 * {@see \CBPDocumentService::getDocumentFields()}. They are not editable: classic entity documents
	 * pass fields to \CCrm{Entity}::Update(), which ignores PARENT_ID_*.
	 */
	public static function getParentFields(int $entityTypeId): array
	{
		$container = Container::getInstance();
		$factory = $container->getFactory($entityTypeId);
		if (is_null($factory))
		{
			return [];
		}

		$parentFields = [];
		foreach ($container->getParentFieldManager()->getParentFieldsInfo($entityTypeId) as $fieldId => $field)
		{
			$parentFields[$fieldId] = [
				'Name' => $field['TITLE'],
				'Type' => static::resolveBPType($field['TYPE']),
				'Options' => static::getFieldOptions($field, $factory),
				'Settings' => static::getFieldSettings($field, $factory),
				'Editable' => false,
				'Required' => false,
				'Multiple' => false,
			];
		}

		return $parentFields;
	}

	private static function getUserFieldsMap(Crm\Service\Factory $factory): array
	{
		$userFields = [];

		$CCrmUserType = new \CCrmUserType(Application::getUserTypeManager(), $factory->getUserFieldEntityId());
		$CCrmUserType->AddBPFields(
			$userFields,
			['PRINTABLE_SUFFIX' => Loc::getMessage('CRM_FIELD_BP_TEXT')]
		);

		foreach ($userFields as &$field)
		{
			if ($field['Type'] === 'UF:date')
			{
				$field['Type'] = 'date';
			}
		}

		return $userFields;
	}

	protected static function isEditableField(array $field): bool
	{
		return $field['TYPE'] !== Crm\Field::TYPE_CRM_PRODUCT_ROW;
	}

	public static function convertFieldId(string $fieldId, int $convertTo = self::CONVERT_TO_BP): string
	{
		$map = [
			Crm\Item::FIELD_NAME_OBSERVERS => 'OBSERVER_IDS',
			Crm\Item::FIELD_NAME_PRODUCTS => 'PRODUCT_IDS',
		];

		if ($fieldId === Crm\Item::FIELD_NAME_CONTACTS)
		{
			return 'CONTACT_IDS';
		}
		if ($convertTo === self::CONVERT_TO_DOCUMENT)
		{
			$map = array_flip($map);
		}

		return array_key_exists($fieldId, $map) ? $map[$fieldId] : $fieldId;
	}

	protected static function getFieldName(Crm\Service\Factory $factory, string $fieldId): string
	{
		$internalFieldIds = [Crm\Item::FIELD_NAME_IS_MANUAL_OPPORTUNITY];
		try
		{
			$fieldName = $factory->getFieldCaption($fieldId);
		}
		catch (ArgumentException $exception)
		{
			$fieldName = $fieldId;
		}

		if ($fieldName === $fieldId || in_array($fieldId, $internalFieldIds, true))
		{
			$fieldName = Loc::getMessage("CRM_BP_DOCUMENT_ITEM_FIELD_{$fieldId}") ?: $fieldName;
		}

		return $fieldName;
	}

	protected static function resolveBPType(string $type): string
	{
		switch ($type)
		{
			case 'integer':
			case 'crm_product_row':
			case 'location':
				return FieldType::INT;

			case 'boolean':
				return FieldType::BOOL;

			case 'crm':
			case 'money':
			case 'url':
			case 'address':
			case 'resourcebooking':
			case 'iblock_section':
			case 'iblock_element':
				return 'UF:' . $type;

			case 'crm_deal':
			case 'crm_company':
			case 'crm_contact':
			case 'crm_entity':
			case 'crm_lead':
				return 'UF:crm';

			case 'enumeration':
			case 'crm_status':
			case 'crm_currency':
			case 'crm_category':
				return FieldType::SELECT;

			case 'employee':
				return FieldType::USER;

			default:
				return $type;
		}
	}

	protected static function getFieldOptions(array $field, Crm\Service\Factory $factory): ?array
	{
		if (array_key_exists('CLASS', $field))
		{
			switch ($field['CLASS'])
			{
				case Crm\Field\Category::class:
					$categories = [];
					foreach (static::getCategories($factory) as $category)
					{
						$categories[$category->getId()] = $category->getName();
					}

					return $categories;

				case Crm\Field\PreviousStageId::class:
				case Crm\Field\Stage::class:
					$stages = [];
					$categories = static::getCategories($factory) ?: [null];
					foreach ($categories as $category)
					{
						foreach (static::getStages($factory, $category) as $stage)
						{
							$stagePrefix = isset($category) ? $category->getName() . '/' : '';
							$stages[$stage['STATUS_ID']] = $stagePrefix . $stage['NAME'];
						}
					}

					return $stages;
			}
		}

		switch ($field['TYPE'])
		{
			case 'crm_contact':
				return ['CONTACT' => 'Y'];

			case 'crm_company':
				return ['COMPANY' => 'Y'];

			case 'crm_deal':
			case 'crm_entity':
			case 'crm_lead':
				if (isset($field['SETTINGS'], $field['SETTINGS']['parentEntityTypeId']))
				{
					$entityType = \CCrmOwnerType::ResolveName($field['SETTINGS']['parentEntityTypeId']);

					return [$entityType => 'Y'];
				}

				return null;

			case 'crm_status':
				return
					array_key_exists('CRM_STATUS_TYPE', $field)
						? \CCrmStatus::GetStatusList($field['CRM_STATUS_TYPE'])
						: []
				;

			case 'crm_currency':
				return \CCrmCurrencyHelper::PrepareListItems();

			default:
				return null;
		}
	}

	protected static function getFieldSettings(array $field, Crm\Service\Factory $factory): ?array
	{
		if (array_key_exists('CLASS', $field))
		{
			switch ($field['CLASS'])
			{
				case Crm\Field\Stage::class:
					$settings = ['Groups' => []];
					foreach (static::getCategories($factory) as $category)
					{
						$stages = [];
						foreach (static::getStages($factory, $category) as $stage)
						{
							$stages[$stage['STATUS_ID']] = $stage['NAME'];
						}

						$settings['Groups'][] = [
							'name' => $category->getName(),
							'category_id' => $category->getId(),
							'items' => $stages,
						];
					}

					return $settings;
			}
		}

		return null;
	}

	protected static function getCategories(Crm\Service\Factory $factory): array
	{
		if ($factory->isCategoriesSupported())
		{
			return $factory->getCategories();
		}
		else
		{
			return [];
		}
	}

	protected static function getStages(Crm\Service\Factory $factory, ?Category $category): Crm\EO_Status_Collection
	{
		return $factory->getStages(isset($category) ? $category->getId() : null);
	}

	protected static function fitEntityFieldsToInterface(array& $entityFields): void
	{
		if (array_key_exists(Crm\Item::FIELD_NAME_CATEGORY_ID, $entityFields))
		{
			$entityFields[Crm\Item::FIELD_NAME_CATEGORY_ID]['Type'] = FieldType::SELECT;
		}
	}

	public static function getSectionName(array $complexDocumentType): ?string
	{
		$normalized = \CBPHelper::normalizeComplexDocumentId($complexDocumentType);
		if (!$normalized)
		{
			return null;
		}

		[,, $documentType] = $normalized;

		$typeId = \CCrmOwnerType::ResolveID($documentType);
		$factory = Container::getInstance()->getFactory($typeId);
		if (!$factory)
		{
			return null;
		}

		if ($factory->isInCustomSection())
		{
			$manager = Container::getInstance()->getAutomatedSolutionManager();
			$sectionIds = CustomSectionProvider::getAllCustomSectionIdsByEntityTypeId($factory->getEntityTypeId());
			foreach ($sectionIds as $sectionId)
			{
				$solution = $manager->getAutomatedSolution((int)$sectionId);
				if ($solution && isset($solution['TITLE']))
				{
					return (string)$solution['TITLE'];
				}
			}
		}

		return null;
	}
}
