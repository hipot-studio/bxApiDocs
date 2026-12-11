<?php

namespace Bitrix\Crm\Controller;

use Bitrix\Crm\Component\EntityDetails\FactoryBased;
use Bitrix\Crm\Component\EntityList\ClientFieldHelper;
use Bitrix\Crm\Entity\EntityEditorConfigScope;
use Bitrix\Crm\Field;
use Bitrix\Crm\Integration\Analytics\Dictionary;
use Bitrix\Crm\Integration\Analytics\KanbanCreateOrigin;
use Bitrix\Crm\Kanban\Entity\Deadlines;
use Bitrix\Crm\Kanban\ViewMode;
use Bitrix\Crm\Multifield\Assembler;
use Bitrix\Crm\Service;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\EditorAdapter;
use Bitrix\Crm\Service\ItemList\CountCache;
use Bitrix\Crm\Service\ItemList\ItemPagePreloader;
use Bitrix\Crm\Settings\RestSettings;
use Bitrix\Crm\UserField\Visibility\VisibilityManager;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacySurfaceGuard;
use Bitrix\Crm\V2\Internal\Service\SystemField\ListRequestSanitizer;
use Bitrix\Crm\V2\Internal\Service\SystemField\Multifield\MultifieldAvailability;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\Component\ParameterSigner;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter\Csrf;
use Bitrix\Main\Engine\Response\BFile;
use Bitrix\Main\Engine\Response\Component;
use Bitrix\Main\Engine\Response\Converter;
use Bitrix\Main\Engine\Response\DataType\Page;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Fields\DateField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\Relations\Relation;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Collection;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Main\ArgumentException;

class Item extends Base
{
	public const MAX_IMPORT_BATCH_SIZE = 20;

	/** YYYY-MM-DD with an optional THH:MM[:SS] and an optional Z|+HH:MM|-HH:MM offset. */
	private const ISO_8601_FILTER_VALUE_PATTERN =
		'/^(\d{4})-(\d{2})-(\d{2})(?:T(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)?)?$/';

	public function configureActions(): array
	{
		$configureActions = parent::configureActions();
		$configureActions['getFile'] = [
			'-prefilters' => [
				Csrf::class,
			],
		];
		$configureActions['getPersonPhoto'] = [
			'-prefilters' => [Csrf::class],
		];

		return $configureActions;
	}

	protected function getFactory(int $entityTypeId): ?Service\Factory
	{
		if (!\CCrmOwnerType::isUseFactoryBasedApproach($entityTypeId))
		{
			$this->addError(ErrorCode::getEntityTypeNotSupportedError($entityTypeId));

			return null;
		}

		$factory = Container::getInstance()->getFactory($entityTypeId);
		if (!$factory)
		{
			$this->addError(new Error(
					Loc::getMessage('CRM_TYPE_TYPE_NOT_FOUND'),
					ErrorCode::NOT_FOUND)
			);

			return null;
		}

		Container::getInstance()->getItemConverter()->preprocessUpperFieldNames(array_keys($factory->getFieldsInfo()));

		return $factory;
	}

	/**
	 * Return data about item by $id.
	 */
	public function getAction(int $id, int $entityTypeId, string $useOriginalUfNames = 'N'): ?array
	{
		$factory = $this->getFactory($entityTypeId);
		if (!$factory)
		{
			return null;
		}

		$select = array_merge(['*'], $this->getMultiFieldsSelect($factory));

		$item = $factory->getItems([
			'select' => $select,
			'filter' => ['=ID' => $id],
		])[0] ?? null;

		if (!$item)
		{
			$this->addError(new Error(
				Loc::getMessage('CRM_TYPE_ITEM_NOT_FOUND'),
				ErrorCode::NOT_FOUND
			));

			return null;
		}
		if (!Container::getInstance()->getUserPermissions()->item()->canReadItem($item))
		{
			$this->addError(new Error(
				Loc::getMessage('CRM_COMMON_READ_ACCESS_DENIED'),
				ErrorCode::ACCESS_DENIED
			));

			return null;
		}

		$items = $this->getJsonForItems($factory, [$item], null, $useOriginalUfNames === 'Y');

		return [
			'item' => $items[$item->getId()],
		];
	}

	public function listAction(
		int $entityTypeId,
		array $select = ['*'],
		array $order = null,
		array $filter = null,
		PageNavigation $pageNavigation = null,
		string $useOriginalUfNames = 'N',
	): ?Page
	{
		$factory = $this->getFactory($entityTypeId);
		if (!$factory)
		{
			return null;
		}
		$parameters = [];

		$isUseOriginalFieldNames = $useOriginalUfNames === 'Y';
		$select = array_combine($select, $select);
		$select = $this->convertFieldNamesToUpper($select, $isUseOriginalFieldNames);
		$select = array_keys($select);

		$select = $this->prepareSelect($factory, $select);
		$parameters['select'] = $select;

		$parameters['filter'] = $this->convertFieldNamesToUpper((array)$filter, $isUseOriginalFieldNames, true);
		$parameters['filter'] = $this->prepareFilter($factory, $parameters['filter']);
		if (!$this->errorCollection->isEmpty())
		{
			return null;
		}

		$allowedFields = $factory->getFieldsCollection()->getFieldNameList();

		$dataClassFields = $factory->getDataClass()::getEntity()->getFields();
		$hasContactIdsField = false;
		foreach ($dataClassFields as $field)
		{
			if ($field->getName() === \Bitrix\Crm\Item::FIELD_NAME_CONTACT_BINDINGS)
			{
				$hasContactIdsField = true;
			}

			if (!($field instanceof Relation) && !in_array($field->getName(), $allowedFields))
			{
				$allowedFields[] = $field->getName();
			}
		}

		$allowedFilterFields = $allowedFields;
		$allowedSortFields = $allowedFields;
		if (($index = array_search('CONTACT_IDS', $allowedSortFields, true)) !== false)
		{
			unset($allowedSortFields[$index]);
		}

		if (!$this->validateFilter($parameters['filter'], $allowedFilterFields))
		{
			return null;
		}
		[$parameters['filter']] = $this->withoutClosedSystemConditions($factory, $parameters['filter'], []);

		if ($factory->isObserversEnabled() && array_key_exists('OBSERVERS', $parameters['filter']))
		{
			$parameters['filter']['OBSERVERS.USER_ID'] = is_null($parameters['filter']['OBSERVERS']) ? null : (array)$parameters['filter']['OBSERVERS'];
			unset($parameters['filter']['OBSERVERS']);
		}

		$contactIdsFilterFieldVariants = ['CONTACT_IDS', '@CONTACT_IDS', '!@CONTACT_IDS'];
		foreach ($contactIdsFilterFieldVariants as $contactIdsFilterFieldVariant)
		{
			if ($hasContactIdsField && !empty($parameters['filter'][$contactIdsFilterFieldVariant]))
			{
				$contactIds = (array)$parameters['filter'][$contactIdsFilterFieldVariant];
				unset($parameters['filter'][$contactIdsFilterFieldVariant]);

				if ($contactIdsFilterFieldVariant === '!@CONTACT_IDS')
				{
					// a negated condition on the binding relation would drop binding rows, not items
					$parameters['filter'][] = [
						'!@ID' => $this->getItemIdsBoundToContactsSql($factory, $contactIds),
					];
				}
				else
				{
					$parameters['filter']['CONTACT_BINDINGS.CONTACT_ID'] = $contactIds;
				}
			}
		}

		// @todo ***recurring need?

		if (is_array($order))
		{
			$parameters['order'] = $this->convertFieldNamesToUpper($order, $isUseOriginalFieldNames);
			$parameters['order'] = $this->convertValuesToUpper(
				$parameters['order'],
				Converter::TO_UPPER | Converter::VALUES
			);

			if (!$this->validateOrder($parameters['order'], $allowedSortFields))
			{
				return null;
			}
			[, $parameters['order']] = $this->withoutClosedSystemConditions($factory, [], $parameters['order']);
		}

		if ($pageNavigation)
		{
			$parameters['offset'] = $pageNavigation->getOffset();
			$parameters['limit'] = $pageNavigation->getLimit();
		}

		$countFilter = $parameters['filter'];
		$offset = $pageNavigation ? (int)$parameters['offset'] : null;
		$limit = $pageNavigation ? (int)$parameters['limit'] : null;

		$items = $factory->getItemsFilteredByPermissions($parameters);
		$items = array_values($this->getJsonForItems($factory, $items, $select, $isUseOriginalFieldNames));

		$rowsCount = count($items);

		return new Page(
			'items',
			$items,
			function() use (
				$factory,
				$entityTypeId,
				$countFilter,
				$rowsCount,
				$offset,
				$limit,
			) {
				return $this->calculateTotal(
					$rowsCount,
					$offset,
					$limit,
					function() use (
						$factory,
						$entityTypeId,
						$countFilter,
						$rowsCount,
						$offset,
					) {
						$countCache = new CountCache();
						$userId = Container::getInstance()->getUserPermissions()->getUserId();
						$forceRefresh = $rowsCount === 0 && $offset !== null && $offset > 0;
						$isRealCountUsed = false;

						if (!$forceRefresh)
						{
							$count = $countCache->getOrLoad(
								$entityTypeId,
								$userId,
								$countFilter,
								static function () use ($factory, $countFilter, &$isRealCountUsed): int {
									$isRealCountUsed = true;

									return $factory->getItemsCountFilteredByPermissions($countFilter);
								},
							);

							if (
								$isRealCountUsed
								|| !$this->isCountRefreshRequired($count, $rowsCount, $offset)
							)
							{
								return $count;
							}
						}

						$count = $factory->getItemsCountFilteredByPermissions($countFilter);
						$countCache->set(
							$entityTypeId,
							$userId,
							$countFilter,
							$count,
						);

						return $count;
					},
				);
			},
		);
	}

	/**
	 * The conditions and the sorting keys of the system fields closed to the reader are dropped silently: a
	 * selection answers what it answers without them (API-09). The pipeline is not known before the read.
	 *
	 * @return array{0: array, 1: array} the filter and the order
	 */
	private function withoutClosedSystemConditions(Service\Factory $factory, array $filter, array $order): array
	{
		$entityTypeId = $factory->getEntityTypeId();
		if (!EntityType::isValid($entityTypeId))
		{
			return [$filter, $order];
		}

		return (new ListRequestSanitizer())->sanitizeTableRequest(
			$filter,
			$order,
			$factory->getDataClass()::getEntity(),
			EntityType::fromId($entityTypeId),
			null,
			(int)Container::getInstance()->getUserPermissions()->getUserId(),
		);
	}

	private function calculateTotal(int $rowsCount, ?int $offset, ?int $limit, callable $realCount): int
	{
		if ($offset === null || $limit === null)
		{
			return $rowsCount;
		}

		if ($rowsCount === 0 && $offset === 0)
		{
			return 0;
		}

		return (int)$realCount();
	}

	private function isCountRefreshRequired(int $count, int $rowsCount, ?int $offset): bool
	{
		return $rowsCount > 0 && $count <= (int)$offset + $rowsCount;
	}

	/**
	 * Delete item by $id.
	 *
	 * @param int $id
	 * @return array|null
	 */
	public function deleteAction(int $entityTypeId, int $id): ?array
	{
		$factory = $this->getFactory($entityTypeId);
		if (!$factory)
		{
			return null;
		}

		$item = $factory->getItem($id);

		if (!$item)
		{
			$this->addError(new Error(
				Loc::getMessage('CRM_TYPE_ITEM_NOT_FOUND'),
				ErrorCode::NOT_FOUND
			));
			return null;
		}
		if (!Container::getInstance()->getUserPermissions()->item()->canDeleteItem($item))
		{
			$this->addError(\Bitrix\Crm\Controller\ErrorCode::getAccessDeniedError());

			return null;
		}

		$categoryId = $item->getCategoryId();

		$context = clone \Bitrix\Crm\Service\Container::getInstance()->getContext();
		if ($this->isRest())
		{
			$context->setAnalytics(['c_section' => Dictionary::SECTION_REST]);
		}
		elseif ($this->request->get('analytics'))
		{
			$context->setAnalytics($this->request->get('analytics'));
		}

		$operation = $factory->getDeleteOperation($item, $context);
		$result = $operation->launch();
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());
			return null;
		}

		if ($this->getScope() === static::SCOPE_AJAX)
		{
			return [
				'redirectUrl' => Container::getInstance()->getRouter()
					->getItemListUrlInCurrentView($entityTypeId, $categoryId),
			];
		}

		return [];
	}

	/**
	 * Process $fields for $item by fields $collection. This method do not perform saving, only set values in $item.
	 *
	 * @param \Bitrix\Crm\Item $item
	 * @param array $fields
	 * @param Field\Collection $collection
	 */
	public function processFields(
		\Bitrix\Crm\Item $item,
		array $fields,
		Field\Collection $collection
	): void
	{
		$fields = $collection->removeHiddenValues($fields);

		foreach($collection as $field)
		{
			$fieldName = $field->getName();
			if (!array_key_exists($fieldName, $fields))
			{
				continue;
			}

			if ($field->isValueEmpty($fields[$fieldName]))
			{
				$item->set($fieldName, null);
				continue;
			}

			if ($field->getType() === Field::TYPE_FILE && !$field->isUserField())
			{
				$this->processSystemFileField($field, $item, $fields[$fieldName]);
			}
			elseif ($field->isFileUserField())
			{
				$this->processFileField($field, $item, $fields[$fieldName]);
			}
			elseif (
				$this->getScope() === self::SCOPE_REST
				&& (
					$field->getType() === Field::TYPE_DATE
					|| $field->getType() === Field::TYPE_DATETIME
				)
			)
			{
				if ($field->getType() === Field::TYPE_DATETIME)
				{
					$convertDateMethod = 'unConvertDateTime';
				}
				else
				{
					$convertDateMethod = 'unConvertDate';
				}
				if($field->isMultiple())
				{
					$result = [];
					$value = (array)$fields[$fieldName];
					foreach($value as $date)
					{
						// can return false and wrong value should not be set in this case:
						$convertedValue = \CRestUtil::$convertDateMethod($date);
						if ($convertedValue)
						{
							$result[] = $convertedValue;
						}
					}
					$item->set($fieldName, $result);
				}
				else
				{
					$convertedValue = \CRestUtil::$convertDateMethod($fields[$fieldName]);
					if ($convertedValue)
					{
						$item->set($fieldName, $convertedValue);
					}
				}
			}
			else
			{
				$value = $fields[$fieldName];
				if ($field->getType() === Field::TYPE_BOOLEAN)
				{
					$value = $this->prepareBooleanFieldValue($value);
				}
				elseif (
					$field->isUserField()
					&& $field->getType() === 'money'
				)
				{
					$value = \CCrmUserType::NormalizeMoneyFieldValueForSave($value);
				}
				$item->set($fieldName, $value);
			}
		}
	}

	protected function processSystemFileField(Field $field, \Bitrix\Crm\Item $item, mixed $value): void
	{
		if (!is_array($value))
		{
			$item->set($field->getName(), $value);

			return;
		}

		if (!array_is_list($value) || count($value) !== 2 || !is_string($value[0]) || !is_string($value[1]))
		{
			throw new ArgumentException(ErrorCode::getFileNotAllowedError($field->getTitle())->getMessage());
		}

		$fileData = \CRestUtil::saveFile($value);
		if (!$fileData)
		{
			throw new ArgumentException(Loc::getMessage('CRM_CONTROLLER_BASE_UPLOAD_FILE_ERROR'));
		}

		$fileUploader = Container::getInstance()->getFileUploader();
		$result = $fileUploader->checkFile($field, $fileData);
		if (!$result->isSuccess())
		{
			throw new ArgumentException(implode('; ', $result->getErrorMessages()));
		}

		$fileId = $fileUploader->saveFileTemporary($field, $fileData);
		if (!$fileId)
		{
			throw new ArgumentException(Loc::getMessage('CRM_CONTROLLER_BASE_UPLOAD_FILE_ERROR'));
		}

		$item->set($field->getName(), $fileId);
	}

	private function extractPersonPhotoWriteInput(Service\Factory $factory, array &$fields): Result
	{
		$result = new Result();
		if (!$factory instanceof Service\Factory\Dynamic || !array_key_exists('PHOTO', $fields))
		{
			return $result;
		}
		$value = $fields['PHOTO'];
		unset($fields['PHOTO']);
		if (!$factory->isPersonEnabled()
			|| ($factory->getFieldsSettings()['PHOTO']['SETTINGS']['DYNAMIC_PERSON_PHOTO'] ?? false) !== true)
		{
			return $result;
		}
		if (!(new Service\PersonPhotoService())->requireDiskAvailable($factory->getEntityTypeId())->isSuccess())
		{
			return $result;
		}
		if (is_string($value) && preg_match('/^(0|[1-9][0-9]*)$/D', $value) === 1
			&& (string)(int)$value === $value)
		{
			$value = (int)$value;
		}
		if ($value !== null && !is_int($value) && !is_array($value))
		{
			return $result->addError(new Error('PHOTO_FILE_NOT_ALLOWED', 'PHOTO_FILE_NOT_ALLOWED'));
		}

		return $result->setData(['input' => $value]);
	}

	public function processFileField(Field $field, \Bitrix\Crm\Item $item, $fileData): void
	{
		$fieldName = $field->getName();
		if ($field->isMultiple())
		{
			$fileData = (array)$fileData;

			$result = [];
			$currentFiles = array_flip($item->get($fieldName) ?? []);
			foreach ($fileData as $file)
			{
				if (isset($file['ID']))
				{
					$fileId = (int)$file['ID'];
					if ($fileId > 0)
					{
						if (isset($currentFiles[$fileId]))
						{
							Container::getInstance()->getFileUploader()->registerFileId($field, $fileId);
							$result[] = $fileId;
						}

						continue;
					}
				}

				$fileId = $this->uploadFile($field, $file);
				if ($fileId > 0)
				{
					$result[] = $fileId;
				}
			}

			$item->set($fieldName, $result);
		}
		else
		{
			if (isset($fileData['ID']))
			{
				if ((int)$fileData['ID'] === $item->get($fieldName))
				{
					Container::getInstance()->getFileUploader()->registerFileId($field, $fileData['ID']);
					return;
				}

				$fileId = 0;
			}
			else
			{
				$fileId = $this->uploadFile($field, $fileData);
			}
			$item->set($fieldName, $fileId);
		}
	}

	protected function prepareBooleanFieldValue($value): bool
	{
		if (is_bool($value))
		{
			return $value;
		}
		if ($value === 'true' || $value === 'y' || $value === 'Y')
		{
			return true;
		}

		return false;
	}

	/**
	 * Add new item with $fields.
	 */
	public function addAction(int $entityTypeId, array $fields, string $useOriginalUfNames = 'N'): ?array
	{
		$factory = $this->getFactory($entityTypeId);
		if (!$factory)
		{
			return null;
		}

		$item = $factory->createItem();
		if (isset($fields['categoryId']))
		{
			$item->setCategoryId((int)$fields['categoryId']);
		}

		if (!Container::getInstance()->getUserPermissions()->item()->canAddItem($item))
		{
			$this->addError(\Bitrix\Crm\Controller\ErrorCode::getAccessDeniedError());

			return null;
		}

		if (isset($fields['fm']) && $factory->isMultiFieldsEnabled())
		{
			$fmValues = $this->getFmValues($fields);
			$this->setFm($item, $fmValues);

			unset($fields['fm']);
		}

		$isUseOriginalUfNames = ($useOriginalUfNames === 'Y');
		$fields = $this->convertFieldNamesToUpper($fields, $isUseOriginalUfNames);
		$photoInput = $this->extractPersonPhotoWriteInput($factory, $fields);
		if (!$photoInput->isSuccess())
		{
			$this->addErrors($photoInput->getErrors());

			return null;
		}
		try
		{
			$this->processFields($item, $fields, $factory->getFieldsCollection());
		}
		catch (ArgumentException $exception)
		{
			$this->addError(new Error($exception->getMessage(), $exception->getCode()));
			return null;
		}

		$operation = $factory->getAddOperation($item);
		if ($operation instanceof \Bitrix\Crm\Service\Operation\Dynamic\PhotoOperationInterface
			&& array_key_exists('input', $photoInput->getData()))
		{
			$operation->setPhotoWriteInput($photoInput->getData()['input']);
		}
		if ($this->getScope() === static::SCOPE_REST)
		{
			if (!RestSettings::getCurrent()?->isRequiredUserFieldCheckEnabled())
			{
				$operation->disableCheckRequiredUserFields();
			}

			$operation->getContext()->setAnalytics(['c_section' => Dictionary::SECTION_REST]);
		}

		$result = $operation->launch();
		if ($result->isSuccess())
		{
			$items = $this->getJsonForItems($factory, [$operation->getItem()], null, $isUseOriginalUfNames);

			return [
				'item' => $items[$item->getId()],
			];
		}

		$this->addErrors($result->getErrors());

		return null;
	}

	/**
	 * Update item by $id with $fields.
	 */
	public function updateAction(int $entityTypeId, int $id, array $fields, string $useOriginalUfNames = 'N'): ?array
	{
		$factory = $this->getFactory($entityTypeId);
		if (!$factory)
		{
			return null;
		}

		$item = $factory->getItem($id);

		if (!$item)
		{
			$this->addError(new Error(
				Loc::getMessage('CRM_TYPE_ITEM_NOT_FOUND'),
				ErrorCode::NOT_FOUND
			));

			return null;
		}
		if (!Container::getInstance()->getUserPermissions()->item()->canUpdateItem($item))
		{
			$this->addError(\Bitrix\Crm\Controller\ErrorCode::getAccessDeniedError());

			return null;
		}

		if (isset($fields['fm']) && $factory->isMultiFieldsEnabled())
		{
			$fmValues = $this->getFmValues($fields);
			$this->setFm($item, $fmValues);

			unset($fields['fm']);
		}

		$isUseOriginalUfNames = ($useOriginalUfNames === 'Y');
		$fields = $this->convertFieldNamesToUpper($fields, $isUseOriginalUfNames);
		$photoInput = $this->extractPersonPhotoWriteInput($factory, $fields);
		if (!$photoInput->isSuccess())
		{
			$this->addErrors($photoInput->getErrors());

			return null;
		}

		try
		{
			$this->processFields($item, $fields, $factory->getFieldsCollection());
		}
		catch (ArgumentException $exception)
		{
			$this->addError(new Error($exception->getMessage(), $exception->getCode()));
			return null;
		}

		$operation = $factory->getUpdateOperation($item);
		if ($operation instanceof \Bitrix\Crm\Service\Operation\Dynamic\PhotoOperationInterface
			&& array_key_exists('input', $photoInput->getData()))
		{
			$operation->setPhotoWriteInput($photoInput->getData()['input']);
		}
		if (
			$this->getScope() === static::SCOPE_REST
			&& !RestSettings::getCurrent()?->isRequiredUserFieldCheckEnabled()
		)
		{
			$operation->disableCheckRequiredUserFields();
		}

		$result = $operation->launch();
		if ($result->isSuccess())
		{
			$items = $this->getJsonForItems($factory, [$operation->getItem()], null, $isUseOriginalUfNames);

			return [
				'item' => $items[$item->getId()],
			];
		}

		$this->addErrors($result->getErrors());

		return null;
	}

	/**
	 * Import new item with $fields.
	 * Allow to set some system fields (CREATED_BY, UPDATED_BY, CREATED_DATE, UPDATED_DATE) for admins
	 * Automation will not be executed for created items
	 */
	public function importAction(int $entityTypeId, array $fields, string $useOriginalUfNames = 'N'): ?array
	{
		$factory = $this->getFactory($entityTypeId);
		if (!$factory)
		{
			return null;
		}

		unset($fields['ID']);

		$fmValues = [];
		if ($factory->isMultiFieldsEnabled())
		{
			$ormObjectConverter = Container::getInstance()->getOrmObjectConverter();
			$ormObjectConverter->convertFieldNameFromUpperCaseToCamelCase('VALUE');
			$ormObjectConverter->convertFieldNameFromUpperCaseToCamelCase('VALUE_TYPE');

			$fmTypes = array_keys(\CCrmFieldMulti::GetEntityTypes());
			foreach ($fmTypes as $fmType)
			{
				$ormObjectConverter->convertFieldNameFromUpperCaseToCamelCase($fmType);

				if (isset($fields[$fmType]))
				{
					$index = 0;
					$fmValues[$fmType] = [];
					foreach ($fields[$fmType] as $fmValue)
					{
						$fmValues[$fmType]['n' . $index++] = $fmValue;
					}
				}
			}
		}

		$isUseOriginalUfNames = $useOriginalUfNames === 'Y';

		$item = $factory->createItem();

		$fields = $this->convertFieldNamesToUpper($fields, $isUseOriginalUfNames);
		$photoInput = $this->extractPersonPhotoWriteInput($factory, $fields);
		if (!$photoInput->isSuccess())
		{
			$this->addErrors($photoInput->getErrors());

			return null;
		}

		try
		{
			$this->processFields($item, $fields, $factory->getFieldsCollection());
		}
		catch (ArgumentException $exception)
		{
			$this->addError(new Error($exception->getMessage(), $exception->getCode()));
			return null;
		}

		if (!empty($fmValues) && $item->hasField(\Bitrix\Crm\Item::FIELD_NAME_FM))
		{
			$fmCollection = $item->get(\Bitrix\Crm\Item::FIELD_NAME_FM);
			Assembler::updateCollectionByArray($fmCollection, $fmValues);
			$item->set(\Bitrix\Crm\Item::FIELD_NAME_FM, $fmCollection);
		}

		if (!Container::getInstance()->getUserPermissions()->item()->canImportItem($item))
		{
			$this->addError(\Bitrix\Crm\Controller\ErrorCode::getAccessDeniedError());

			return null;
		}

		$operation = $factory->getImportOperation($item);
		$inputFieldNames = array_intersect(
			array_keys($factory->getFieldsCollection()->removeHiddenValues($fields)),
			$factory->getFieldsCollection()->getFieldNameList(),
		);
		$operation->setInputFieldNames($inputFieldNames);
		if ($operation instanceof \Bitrix\Crm\Service\Operation\Dynamic\PhotoOperationInterface
			&& array_key_exists('input', $photoInput->getData()))
		{
			$operation->setPhotoWriteInput($photoInput->getData()['input']);
		}
		if (
			$this->getScope() === static::SCOPE_REST
			&& !RestSettings::getCurrent()?->isRequiredUserFieldCheckEnabled()
		)
		{
			$operation->disableCheckRequiredUserFields();
		}

		$result = $operation->launch();
		if ($result->isSuccess())
		{
			return [
				'item' => [
					'id' => $item->getId(),
				],
			];
		}

		$this->addErrors($result->getErrors());

		return null;
	}

	public function batchImportAction(int $entityTypeId, array $data, string $useOriginalUfNames = 'N'): ?array
	{
		$factory = $this->getFactory($entityTypeId);
		if (!$factory)
		{
			return null;
		}

		if (count($data) > self::MAX_IMPORT_BATCH_SIZE)
		{
			$this->addError(new Error(
				'You can only import ' . self::MAX_IMPORT_BATCH_SIZE . ' items at a time',
				'MAX_IMPORT_BATCH_SIZE_EXCEEDED'
			));

			return null;
		}

		$executionResult = [];

		foreach ($data as $itemKey => $itemData)
		{
			$itemData = is_array($itemData) ? $itemData : [];
			$itemResult = $this->importAction($entityTypeId, $itemData, $useOriginalUfNames);

			$error = $this->getErrors()[0] ?? null;

			$executionResult[$itemKey] = $error
				? [
					'error' => $error->getCode(),
					'error_description' => $error->getMessage(),
				]
				: $itemResult
			;
			$this->errorCollection->clear();
		}

		return [
			'items' => $executionResult,
		];
	}

	/**
	 * Return editor for item by $id.
	 *
	 * @param int $id
	 * @param string|null $guid
	 * @param string|null $configId
	 * @param int|null $categoryId
	 * @param string|null $stageId
	 * @param array $params
	 * @return Component|null
	 */
	public function getEditorAction(
		int $entityTypeId,
		int $id,
		string $guid = null,
		string $configId = null,
		int $categoryId = null,
		string $stageId = null,
		string $viewMode = null,
		array $params = []
	): ?Component
	{
		$factory = $this->getFactory($entityTypeId);
		if (!$factory)
		{
			return null;
		}
		$componentName = $params['componentName']
			?? Container::getInstance()->getRouter()->getItemDetailComponentName($entityTypeId);
		if (!$componentName)
		{
			$this->addError(new Error('Component for entity ' . $entityTypeId . ' not found'));
			return null;
		}

		$componentClassName = \CBitrixComponent::includeComponentClass($componentName);
		$component = new $componentClassName();
		if (!($component instanceof FactoryBased))
		{
			$this->addError(new Error('Component for entity ' . $entityTypeId . ' not found'));
			return null;
		}
		//@codingStandardsIgnoreStart
		$component->initComponent($componentName);
		$component->arParams = [
			'ENTITY_TYPE_ID' => $entityTypeId,
			'ENTITY_ID' => $id,
			'categoryId' => $categoryId,
			'skipFields' => [
				$factory->getEntityFieldNameByMap(\Bitrix\Crm\Item::FIELD_NAME_STAGE_ID),
			],
		];
		//@codingStandardsIgnoreEnd

		$component->init();
		if (!empty($component->getErrors()))
		{
			$this->addErrors($component->getErrors());
			return null;
		}

		$component->initializeEditorAdapter();

		$editorConfig = $component->getEditorConfig();
		$editorConfig['ENTITY_CONFIG'] = $component->getInlineEditorEntityConfig();

		$hostColumnId = $params['HOST_COLUMN_FOR_QUICK_EDITOR_ID'] ?? null;
		$actualCategoryId = (int)($editorConfig['CONTEXT']['CATEGORY_ID'] ?? 0);
		$kanbanViewMode = $viewMode ?? ViewMode::MODE_STAGES;
		if (
			$id === 0
			&& ($params['IS_EMBEDDED'] ?? 'Y') === 'Y'
			&& ($editorConfig['IS_COPY_MODE'] ?? false) === false
			&& is_string($hostColumnId)
			&& $hostColumnId !== ''
			&& $stageId === $hostColumnId
			&& KanbanCreateOrigin::isValidColumn($entityTypeId, $actualCategoryId, $hostColumnId, $kanbanViewMode)
		)
		{
			$origin = KanbanCreateOrigin::issue(
				\CCrmSecurityHelper::GetCurrentUserID(),
				$entityTypeId,
				$actualCategoryId,
				$hostColumnId,
				$kanbanViewMode,
			);
			if ($origin !== null)
			{
				$editorConfig['CONTEXT']['PARAMS'] = array_merge(
					(array)($editorConfig['CONTEXT']['PARAMS'] ?? []),
					[
						'VIEW_MODE' => $kanbanViewMode,
						'KANBAN_CREATE_COLUMN_ID' => $hostColumnId,
					],
				);
				foreach ($editorConfig['ENTITY_CONTROLLERS'] as &$controller)
				{
					if (($controller['type'] ?? null) === 'analytics_controller')
					{
						$controller['config']['kanbanCreateOrigin'] = $origin;
					}
				}
				unset($controller);
			}
		}

		if ($stageId)
		{
			$editorConfig['CONTEXT']['STAGE_ID'] = $stageId;
		}

		// In the deadlines mode we have to set actual_date and first stage for new entity
		if (
			$viewMode === ViewMode::MODE_DEADLINES &&
			Deadlines\DeadlinesStageManager::isEntitySupportDeadlines($entityTypeId)
		)
		{
			$fieldName = Deadlines\DeadlinesStageManager::dateFieldByEntityType($entityTypeId);
			$deadLinePeriods = new Deadlines\DatePeriods();

			$actualDate = $deadLinePeriods->calculateDateByStage($stageId);
			$stages = $factory->getStages()->getStatusIdList();
			$editorConfig['ENTITY_DATA'][$fieldName] = $actualDate;
			$editorConfig['CONTEXT']['STAGE_ID'] = $stages[0] ?? null ;
			$editorConfig['CONTEXT']['VIEW_MODE'] = ViewMode::MODE_DEADLINES;
			$editorConfig['CONTEXT']['DEADLINE_STAGE'] = $stageId;
		}

		// In ACTIVITIES mode, propagate viewMode through CONTEXT.PARAMS so the editor
		// merges it into the save payload. saveAction() consumes it to drive auto-TODO
		// creation matching the activity column the user clicked "+".
		if ($viewMode === ViewMode::MODE_ACTIVITIES)
		{
			$editorConfig['CONTEXT']['PARAMS'] = array_merge(
				(array)($editorConfig['CONTEXT']['PARAMS'] ?? []),
				[
					'VIEW_MODE' => ViewMode::MODE_ACTIVITIES,
					\Bitrix\Crm\Kanban\Entity\EntityActivities::ACTIVITY_STAGE_ID => $stageId,
				]
			);
		}

		$forceDefaultConfig = $params['forceDefaultConfig'] ?? 'N';
		$editorConfig['FORCE_DEFAULT_CONFIG'] = ($forceDefaultConfig === 'Y');
		$editorConfig['IS_EMBEDDED'] = ($params['IS_EMBEDDED'] ?? 'Y') === 'Y';
		$editorConfig['GUID'] = $guid ?? $editorConfig['GUID'];
		$editorConfig['CONFIG_ID'] = $configId ?? $editorConfig['CONFIG_ID'];
		$enableSingleSectionCombining = ($params['enableSingleSectionCombining'] ?? 'Y') === 'Y';

		//@codingStandardsIgnoreStart
		$editorConfig['COMPONENT_AJAX_DATA']['SIGNED_PARAMETERS'] = ParameterSigner::signParameters(
			$component->getName(),
			$component->arParams
		);
		//@codingStandardsIgnoreEnd

		if (isset($params['ANALYTICS_CONFIG']) && is_array($params['ANALYTICS_CONFIG']))
		{
			$editorConfig['ANALYTICS_CONFIG'] = $params['ANALYTICS_CONFIG'];
		}

		$editorConfig = self::applyPostFormAnalyticsData($editorConfig, $params);

		$disabledOptions = [
			'ENABLE_SECTION_EDIT',
			'ENABLE_SECTION_CREATION',
			'ENABLE_SECTION_DRAG_DROP',
			'ENABLE_FIELD_DRAG_DROP',
			'ENABLE_MODE_TOGGLE',
			'ENABLE_TOOL_PANEL',
			'ENABLE_BOTTOM_PANEL',
			'ENABLE_USER_FIELD_CREATION',
			'ENABLE_PAGE_TITLE_CONTROLS',
			'ENABLE_FIELDS_CONTEXT_MENU',
			'ENABLE_PERSONAL_CONFIGURATION_UPDATE',
			'ENABLE_COMMON_CONFIGURATION_UPDATE',
			'ENABLE_CONFIG_SCOPE_TOGGLE',
			'ENABLE_SETTINGS_FOR_ALL',
			'ENABLE_REQUIRED_FIELDS_INJECTION',
		];
		foreach ($disabledOptions as $option)
		{
			$value = $params[$option] ?? false;
			$editorConfig[$option] = match (true){
				in_array($value, ['true', 'Y'], true) => true,
				in_array($value, ['false', 'N'], true) => false,
				default => $value,
			};
		}

		$editorConfig['ENABLE_USER_FIELD_MANDATORY_CONTROL'] = true;
		$editorConfig['ENABLE_AJAX_FORM'] = true;
		$editorConfig['ENABLE_COMMUNICATION_CONTROLS'] = ($params['ENABLE_COMMUNICATION_CONTROLS'] ?? 'Y') === 'Y';
		$editorConfig['ENABLE_VISIBILITY_POLICY'] = ($params['ENABLE_VISIBILITY_POLICY'] ?? 'Y') === 'Y';
		$editorConfig['ENABLE_AVAILABLE_FIELDS_INJECTION'] = ($params['ENABLE_AVAILABLE_FIELDS_INJECTION'] ?? 'N') === 'Y';
		$editorConfig['ENABLE_EXTERNAL_LAYOUT_RESOLVERS'] = ($params['ENABLE_EXTERNAL_LAYOUT_RESOLVERS'] ?? 'N') === 'Y';
		$editorConfig['SHOW_EMPTY_FIELDS'] = ($params['SHOW_EMPTY_FIELDS'] ?? 'N') === 'Y';
		$editorConfig['READ_ONLY'] = ($params['READ_ONLY'] ?? 'N') === 'Y';
		$editorConfig['ENABLE_CONFIGURATION_UPDATE'] = ($params['ENABLE_CONFIGURATION_UPDATE'] ?? 'Y') === 'Y';
		$editorConfig['ENABLE_REQUIRED_USER_FIELD_CHECK'] = ($params['ENABLE_REQUIRED_USER_FIELD_CHECK'] ?? 'Y') === 'Y';
		$editorConfig['HOST_COLUMN_FOR_QUICK_EDITOR_ID'] = $params['HOST_COLUMN_FOR_QUICK_EDITOR_ID'] ?? null;

		$allowedInitialModes = ['view', 'edit'];
		$editorConfig['INITIAL_MODE'] = in_array($params['INITIAL_MODE'] ?? null, $allowedInitialModes, true)
			? $params['INITIAL_MODE']
			: 'edit'
		;

		if (isset($params['SCOPE']) && EntityEditorConfigScope::isDefined($params['SCOPE']))
		{
			$editorConfig['SCOPE'] = $params['SCOPE'];
		}

		$requiredFields = array_unique($params['requiredFields'] ?? []);
		$entityConfig = $editorConfig['ENTITY_CONFIG'];
		if (!empty($requiredFields))
		{
			$entityConfig = [
				[
					'elements' => [],
				],
			];

			foreach ($requiredFields as $field)
			{
				$entityConfig[0]['elements'][] = ['name' => $field];
			}

			$editorConfig['ENTITY_FIELDS'] = EditorAdapter::markFieldsAsRequired($editorConfig['ENTITY_FIELDS'], $requiredFields);
		}

		if ($enableSingleSectionCombining)
		{
			$editorConfig['ENTITY_CONFIG'] = EditorAdapter::combineConfigIntoOneSection($entityConfig, $params['title'] ?? '');
		}

		return new Component('bitrix:crm.entity.editor', '', $editorConfig);
	}

	private static function applyPostFormAnalyticsData(array $editorConfig, array $params): array
	{
		$postFormAnalytics = $params['POST_FORM_ANALYTICS_DATA']['data'] ?? null;
		if (!is_array($postFormAnalytics))
		{
			return $editorConfig;
		}

		$editorConfig['COMPONENT_AJAX_DATA']['POST_FORM_ANALYTICS'] = $postFormAnalytics;
		if (isset($editorConfig['ENTITY_CONTROLLERS']) && is_array($editorConfig['ENTITY_CONTROLLERS']))
		{
			foreach ($editorConfig['ENTITY_CONTROLLERS'] as &$controller)
			{
				if (($controller['type'] ?? null) === 'analytics_controller')
				{
					$controller['config']['postFormAnalytics'] = $postFormAnalytics;
				}
			}
			unset($controller);
		}

		return $editorConfig;
	}

	/**
	 * Prepare filter for getList.
	 *
	 * @param array $filter
	 * @return array
	 */
	public function prepareFilter(Service\Factory $factory, array $filter): array
	{
		if($this->getScope() === static::SCOPE_REST)
		{
			$this->convertDateTimeFilterValues($filter, $this->getDateTimeFilterFieldTypes($factory));
		}
		else
		{
			// the keys lose their dots first: '>=BEGIN.DATE' filters by BEGINDATE and must be checked as well
			$filter = $this->removeDotsFromKeys($filter);
			$this->normalizeDateTimeFilterValues($filter, $this->getDateTimeFilterFieldTypes($factory));

			return $filter;
		}

		return $this->removeDotsFromKeys($filter);
	}

	/**
	 * Brings date/datetime filter values to the site format: CSQLWhere understands only it and puts
	 * anything else into SQL as an empty literal. Site format values are kept, strict ISO-8601 is
	 * converted, any other value is refused with an error.
	 *
	 * @param array<string, string> $fieldTypesByName field name => Field::TYPE_DATE|Field::TYPE_DATETIME
	 */
	private function normalizeDateTimeFilterValues(array &$filter, array $fieldTypesByName): void
	{
		$inFilters = [];
		foreach ($filter as $key => &$value)
		{
			$type = null;
			$prefix = null;
			foreach ($fieldTypesByName as $fieldName => $fieldType)
			{
				if (is_string($key) && $this->isCorrectFieldName($key, $fieldName))
				{
					$type = $fieldType;
					$prefix = str_replace($fieldName, '', $key);
					break;
				}
			}

			if ($type === null)
			{
				if (is_array($value))
				{
					$this->normalizeDateTimeFilterValues($value, $fieldTypesByName);
				}

				continue;
			}

			if (is_array($value))
			{
				// an array under other prefixes is refused by Validator\Filter
				if (!in_array($prefix, ['', '=', '!=', '@', '!@'], true))
				{
					continue;
				}

				$isValid = true;
				foreach ($value as &$item)
				{
					$isValid = $this->normalizeDateTimeFilterValue($item, $type) && $isValid;
				}
				unset($item);
			}
			else
			{
				$isValid = $this->normalizeDateTimeFilterValue($value, $type);
			}

			if (!$isValid)
			{
				$this->addError(new Error(
					"Invalid filter: field '{$key}' has invalid value",
					ErrorCode::INVALID_ARG_VALUE,
				));
			}
			elseif ($prefix === '@' && is_array($value))
			{
				$inFilters[$key] = $fieldName;
			}
		}
		unset($value);

		// CSQLWhere builds IN for a date field from an SQL expression only, an array there fails;
		// '=' with an array is the same IN. A subfilter keeps the meaning under any LOGIC
		foreach ($inFilters as $key => $fieldName)
		{
			$filter[] = ['=' . $fieldName => $filter[$key]];
			unset($filter[$key]);
		}
	}

	private function normalizeDateTimeFilterValue(mixed &$value, string $type): bool
	{
		if ($value === null || $value === '')
		{
			return true;
		}

		if (!is_string($value))
		{
			return false;
		}

		$siteFormats = [
			Date::getFormat(),
			DateTime::getFormat(),
			str_replace(':s', '', DateTime::getFormat()),
		];
		foreach ($siteFormats as $format)
		{
			$parsed = \DateTime::createFromFormat($format, $value);
			$errors = \DateTime::getLastErrors();
			if ($parsed !== false && ($errors === false || $errors['warning_count'] + $errors['error_count'] === 0))
			{
				return true;
			}
		}

		if (
			!preg_match(self::ISO_8601_FILTER_VALUE_PATTERN, $value, $matches)
			|| !checkdate((int)$matches[2], (int)$matches[3], (int)$matches[1])
		)
		{
			return false;
		}

		if ($type === Field::TYPE_DATE)
		{
			// a calendar date: the time and the offset are dropped without any timezone shift
			$value = (new Date("{$matches[1]}-{$matches[2]}-{$matches[3]}", 'Y-m-d'))->toString();
		}
		else
		{
			// the moment in user time, as CSQLWhere subtracts the user offset; the same as
			// CRestUtil::unConvertDateTime($value, true) without depending on the rest module
			$timestamp = (new \DateTimeImmutable($value))->getTimestamp() + \CTimeZone::GetOffset();
			$value = ConvertTimeStamp($timestamp, 'FULL');
		}

		return true;
	}

	/**
	 * Collects date/datetime filterable field types indexed by name.
	 *
	 * Besides the CRM fields collection it inspects the ORM entity too: some filterable
	 * system fields (e.g. DATE_CREATE) are absent from the collection. Without conversion
	 * an unparseable value for such a field reaches SQL as an empty datetime literal ('')
	 * and crashes on a strict DBMS (MySQL 8.0: "Incorrect DATETIME value: ''").
	 *
	 * @return array<string, string> field name => Field::TYPE_DATE|Field::TYPE_DATETIME
	 */
	private function getDateTimeFilterFieldTypes(Service\Factory $factory): array
	{
		$fieldTypesByName = [];

		foreach ($factory->getFieldsCollection() as $field)
		{
			$type = $field->getType();
			if ($type === Field::TYPE_DATE || $type === Field::TYPE_DATETIME)
			{
				$fieldTypesByName[$field->getName()] = $type;
			}
		}

		foreach ($factory->getDataClass()::getEntity()->getFields() as $ormField)
		{
			$name = $ormField->getName();
			if (isset($fieldTypesByName[$name]))
			{
				continue;
			}
			if ($ormField instanceof DatetimeField)
			{
				$fieldTypesByName[$name] = Field::TYPE_DATETIME;
			}
			elseif ($ormField instanceof DateField)
			{
				$fieldTypesByName[$name] = Field::TYPE_DATE;
			}
		}

		return $fieldTypesByName;
	}

	private function getItemIdsBoundToContactsSql(Service\Factory $factory, array $contactIds): SqlExpression
	{
		$query = $factory->getDataClass()::query()
			->setSelect([\Bitrix\Crm\Item::FIELD_NAME_ID])
			->whereIn(\Bitrix\Crm\Item::FIELD_NAME_CONTACT_BINDINGS . '.CONTACT_ID', $contactIds)
		;

		return new SqlExpression($query->getQuery());
	}

	protected function prepareSelect(Service\Factory $factory, array $select): array
	{
		if (in_array('*', $select, true))
		{
			return array_merge(['*'], $this->getMultiFieldsSelect($factory));
		}

		$select = array_values($select);
		$select = $this->removeDotsFromValues($select);

		if (in_array('UF_*', $select, true))
		{
			foreach ($factory->getFieldsCollection() as $field)
			{
				if ($field->isUserField())
				{
					$select[] = $field->getName();
				}
			}
		}

		$isFmSelected =
			$factory->isMultiFieldsEnabled()
			&& in_array(\Bitrix\Crm\Item::FIELD_NAME_FM, $select, true)
		;

		$select = array_values(array_filter($select, static function ($fieldName) use ($factory) {
			return $factory->isFieldExists($fieldName);
		}));

		if ($isFmSelected)
		{
			if (empty($select))
			{
				// an empty select is read as '*' further down, so fm alone is returned with the item id
				$select[] = \Bitrix\Crm\Item::FIELD_NAME_ID;
			}
			// fm is not an entity field, so it does not survive the check above
			// it is safe in the orm select: Service\Factory::getItems() unsets it before the query
			$select[] = \Bitrix\Crm\Item::FIELD_NAME_FM;
			$select = array_values(array_unique($select));
		}

		return $select;
	}

	/**
	 * Return information about fields.
	 *
	 * @return array|null
	 */
	public function fieldsAction(int $entityTypeId, string $useOriginalUfNames = 'N'): ?array
	{
		$factory = $this->getFactory($entityTypeId);
		if (!$factory)
		{
			return null;
		}
		if (!Container::getInstance()->getUserPermissions()->entityType()->canReadItems($entityTypeId))
		{
			$this->addError(new Error(
				Loc::getMessage('CRM_COMMON_READ_ACCESS_DENIED'),
				ErrorCode::ACCESS_DENIED
			));

			return null;
		}

		$fieldsInfo = $this->withoutClosedSystemFields(
			$factory->getFieldsInfo() + $factory->getUserFieldsInfo(),
			$entityTypeId,
		);

		return [
			'fields' => $this->prepareFieldsInfo($fieldsInfo, $useOriginalUfNames === 'Y'),
		];
	}

	/**
	 * The descriptions without the system fields closed to the reader, as `crm.<entity>.fields` has them
	 * (API-62). The method knows no pipeline: a field closed in any pipeline of the entity type is left out.
	 */
	private function withoutClosedSystemFields(array $fieldsInfo, int $entityTypeId): array
	{
		if (!EntityType::isValid($entityTypeId))
		{
			return $fieldsInfo;
		}

		$openNames = (new LegacySurfaceGuard())->filterNames(
			array_keys($fieldsInfo),
			EntityType::fromId($entityTypeId),
			null,
			(int)Container::getInstance()->getUserPermissions()->getUserId(),
			NameDictionary::Canonical,
		);

		return array_intersect_key($fieldsInfo, array_flip($openNames));
	}

	/**
	 * Return file content of item with $id by $fieldName and $file_id.
	 *
	 * @param int $id
	 * @param string $fieldName
	 * @param int $fileId
	 * @param int|null $entityTypeId
	 * @return BFile|null
	 */
	public function getFileAction(
		int $entityTypeId,
		int $id,
		string $fieldName,
		int $fileId
	): ?BFile
	{
		$factory = $this->getFactory($entityTypeId);
		if (!$factory)
		{
			return null;
		}

		$isClientContactField = $this->isClientContactField($factory, $fieldName);
		$isClientCompanyField = !$isClientContactField && $this->isClientCompanyField($factory, $fieldName);
		$itemFieldName = match (true)
		{
			$isClientContactField => 'CONTACT_ID',
			$isClientCompanyField => 'COMPANY_ID',
			default => $fieldName,
		};
		$item = $this->getPermittedReadItem($factory, $id, $itemFieldName);
		if (!$item || $this->isFieldClosedToTheReader($factory, $item, $itemFieldName))
		{
			return null;
		}
		$value = null;
		$field = null;

		if ($isClientContactField)
		{
			$value = $this->getClientFileFieldValue(
				$fieldName,
				\CCrmOwnerType::Contact,
				(int)$item->getContactId(),
				['CONTACT_PHOTO'],
			);
		}
		elseif ($isClientCompanyField)
		{
			$value = $this->getClientFileFieldValue(
				$fieldName,
				\CCrmOwnerType::Company,
				(int)$item->getCompanyId(),
				['COMPANY_LOGO'],
			);
		}
		else
		{
			$field = $factory->getFieldsCollection()->getField($fieldName);
			if (!$field || !$field->isFileUserField())
			{
				$this->addError(new Error('Field ' . $fieldName . ' is not a file field'));

				return null;
			}
			$value = $item->get($fieldName);
		}
		if (!$value)
		{
			return null;
		}

		if ((int)$value === $fileId && $fileId > 0)
		{
			return $this->createFileResponse($fileId);
		}
		if (is_array($value))
		{
			Collection::normalizeArrayValuesByInt($value);
			if (in_array($fileId, $value, true))
			{
				return $this->createFileResponse($fileId);
			}
		}

		return null;
	}

	/**
	 * A field closed to the reader in the pipeline of the item answers as a field without a value: a file of
	 * the client matched by its identifier would tell the client the field binds the item to (API-62). A file
	 * field of the client itself (the photo, the logo) is checked on the client, its owner (decision 59).
	 * A user field hidden from the reader by the visibility settings is closed the same way.
	 */
	private function isFieldClosedToTheReader(Service\Factory $factory, \Bitrix\Crm\Item $item, string $fieldName): bool
	{
		$entityTypeId = $factory->getEntityTypeId();
		$userId = (int)Container::getInstance()->getUserPermissions()->getUserId();
		if (in_array($fieldName, VisibilityManager::getNotAccessibleFields($entityTypeId, null, $userId), true))
		{
			return true;
		}

		if (!EntityType::isValid($entityTypeId))
		{
			return false;
		}

		$categoryIds = $factory->isCategoriesSupported() ? [(int)$item->getCategoryId()] : null;
		$openNames = (new LegacySurfaceGuard())->filterNames(
			[$fieldName],
			EntityType::fromId($entityTypeId),
			$categoryIds,
			$userId,
			NameDictionary::Canonical,
		);

		return $openNames === [];
	}

	public function getPersonPhotoAction(
		int $entityTypeId,
		int $id,
		$attachedObjectId = null,
		string $format = '',
		string $variant = 'original',
	): ?\Bitrix\Main\HttpResponse
	{
		if (is_string($attachedObjectId) && preg_match('/^[1-9][0-9]*$/D', $attachedObjectId) === 1
			&& (string)(int)$attachedObjectId === $attachedObjectId)
		{
			$attachedObjectId = (int)$attachedObjectId;
		}
		$userId = (int)($this->getCurrentUser()?->getId() ?? 0);
		if ($userId <= 0 || $id <= 0 || !is_int($attachedObjectId) || $attachedObjectId <= 0
			|| $format !== 'attached-v2'
			|| !\CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId)
			|| !in_array($variant, ['original', 'preview'], true))
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}
		$pool = \Bitrix\Main\Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$resolved = (new Service\PersonPhotoService())->readablePhotos($userId, [
				['typeId' => $entityTypeId, 'itemId' => $id],
			]);
			$photo = $resolved->isSuccess() ? ($resolved->getData()[$entityTypeId . ':' . $id] ?? null) : null;
			if ($photo === null || $photo['proof'] === null || $photo['photoId'] !== $attachedObjectId)
			{
				$this->addError(ErrorCode::getAccessDeniedError());

				return null;
			}
			// Authorization precedes materialization and the standard response's conditional/range handling.
			$data = $this->getPersonPhotoFileData($photo['proof']['bFileId'], $variant);
			if ($data === null)
			{
				$this->addError(ErrorCode::getNotFoundError());

				return null;
			}
			$file = new \Bitrix\Main\IO\File($data['tmp_name']);
			$info = (new \Bitrix\Main\File\Image($data['tmp_name']))->getInfo();
			if (!$file->isReadable() || !$info)
			{
				$this->addError(ErrorCode::getNotFoundError());

				return null;
			}

			return BFile::createByFileData([
				'tmp_name' => $data['tmp_name'],
				'name' => (string)$data['name'],
				'size' => $file->getSize(),
				'ORIGINAL_NAME' => (string)$data['name'],
				'CONTENT_TYPE' => (string)$info->getMime(),
				'WIDTH' => $info->getWidth(),
				'HEIGHT' => $info->getHeight(),
			])->showInline(true)->addHeader('X-Content-Type-Options', 'nosniff');
		}
		catch (\Throwable)
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function getPersonPhotoFileData(int $bFileId, string $variant): ?array
	{
		if ($variant === 'preview' && function_exists('imagecreatetruecolor'))
		{
			try
			{
				$preview = \CFile::ResizeImageGet(
					$bFileId, ['width' => 200, 'height' => 200], BX_RESIZE_IMAGE_PROPORTIONAL, true, false, true,
				);
				if (is_array($preview) && !empty($preview['src']))
				{
					$source = (string)$preview['src'];
					if (str_starts_with($source, '/'))
					{
						$source = \Bitrix\Main\Application::getDocumentRoot() . $source;
					}
					$resized = \CFile::MakeFileArray($source);
					if (is_array($resized) && (string)\CFile::CheckImageFile($resized) === '')
					{
						return $resized;
					}
				}
			}
			catch (\Throwable)
			{
				// The original remains a safe image preview when the optional resize engine is unavailable.
			}
		}
		$data = \CFile::MakeFileArray($bFileId);
		if (!is_array($data) || (string)\CFile::CheckImageFile($data) !== '')
		{
			return null;
		}

		return $data;
	}

	private function createFileResponse(int $fileId): ?BFile
	{
		$file = \CFile::getFileArray($fileId);
		if (!$file)
		{
			$this->addError(new Error(Loc::getMessage('FILE_NOT_FOUND'), ErrorCode::FILE_NOT_FOUND));

			return null;
		}

		return BFile::createByFileData($file);
	}

	protected function getPermittedReadItem(
		Service\Factory $factory,
		int $itemId,
		string $fieldName,
	): ?\Bitrix\Crm\Item
	{
		$fieldsToSelect = [
			\Bitrix\Crm\Item::FIELD_NAME_ID,
			$fieldName,
		];
		if ($factory->isCategoriesSupported())
		{
			$fieldsToSelect[] = \Bitrix\Crm\Item::FIELD_NAME_CATEGORY_ID; // for permissions checks
		}
		$item = $factory->getItem($itemId, $fieldsToSelect);
		if (!$item)
		{
			$this->addError(new Error(
				Loc::getMessage('CRM_TYPE_ITEM_NOT_FOUND'),
				ErrorCode::NOT_FOUND,
			));

			return null;
		}

		if (!Container::getInstance()->getUserPermissions()->item()->canReadItem($item))
		{
			$this->addError(new Error(
				Loc::getMessage('CRM_COMMON_READ_ACCESS_DENIED'),
				ErrorCode::ACCESS_DENIED,
			));

			return null;
		}

		return $item;
	}

	protected function isClientContactField(Service\Factory $factory, string $fieldName): bool
	{
		return
			$factory->isClientContactEnabled()
			&& $this->isClientField($fieldName, \CCrmOwnerType::Contact)
		;
	}

	protected function isClientCompanyField(Service\Factory $factory, string $fieldName): bool
	{
		return
			$factory->isClientCompanyEnabled()
			&& $this->isClientField($fieldName, \CCrmOwnerType::Company)
		;
	}

	protected function isClientField(string $fieldId, int $clientEntityTypeId): bool
	{
		$clientFieldHelper = new ClientFieldHelper($clientEntityTypeId);

		return $clientFieldHelper->isClientFieldId($fieldId);
	}

	protected function getClientFileFieldValue(
		string $fieldId,
		int $clientEntityTypeId,
		int $clientEntityId,
		array $allowedBaseFields = [],
	): mixed {
		$clientFieldHelper = new ClientFieldHelper($clientEntityTypeId);
		$factory = $this->getFactory($clientEntityTypeId);
		if (!$factory || $clientEntityId <= 0)
		{
			return null;
		}

		$fieldIdWithoutPrefix = $clientFieldHelper->getFieldIdWithoutPrefix($fieldId);
		$item = $this->getPermittedReadItem($factory, $clientEntityId, $fieldIdWithoutPrefix);
		if (!$item || $this->isFieldClosedToTheReader($factory, $item, $fieldIdWithoutPrefix))
		{
			return null;
		}

		if (in_array($fieldId, $allowedBaseFields, true))
		{
			return $item->get($fieldIdWithoutPrefix);
		}

		$field = $factory->getFieldsCollection()->getField($fieldIdWithoutPrefix);
		if (!$field || !$field->isFileUserField())
		{
			$this->addError(new Error('Field ' . $fieldId . ' is not a client file field'));

			return null;
		}

		return $item->get($fieldIdWithoutPrefix);
	}

	/**
	 * @param Service\Factory $factory
	 * @param \Bitrix\Crm\Item[] $items
	 * @return array
	 */
	protected function getJsonForItems(
		Service\Factory $factory,
		array $items,
		array $select = null,
		bool $useOriginalUfNames = false,
	): array
	{
		$result = [];

		$isCheckSelect = (is_array($select) && !in_array('*', $select, true));
		$isSelectAware = $select !== null;
		$isSerializeSelectOnly = $isSelectAware && $isCheckSelect;
		$isFmRequested =
			!$isSerializeSelectOnly
			|| in_array(\Bitrix\Crm\Item::FIELD_NAME_FM, $select, true)
		;
		$isFmNeeded = $factory->isMultiFieldsEnabled() && $isFmRequested;

		if ($isSelectAware)
		{
			(new ItemPagePreloader())->preload($factory, $items, $isCheckSelect ? $select : null, $isFmNeeded);
		}
		$itemConverter = Container::getInstance()->getItemConverter();
		$personPhotos = [];
		if (Container::getInstance()->getContext()->getScope() === Service\Context::SCOPE_REST
			&& $factory instanceof Service\Factory\Dynamic && $factory->isPersonEnabled()
			&& ($factory->getFieldsSettings()['PHOTO']['SETTINGS']['DYNAMIC_PERSON_PHOTO'] ?? false) === true
			&& (!$isSerializeSelectOnly || in_array('PHOTO', $select, true)))
		{
			$owners = array_map(static fn(\Bitrix\Crm\Item $item): array => [
				'typeId' => $item->getEntityTypeId(), 'itemId' => $item->getId(),
				'categoryId' => (int)$item->getCategoryId(),
			], $items);
			$batch = $itemConverter->getBatch($owners, Container::getInstance()->getContext()->getUserId());
			$personPhotos = $batch->isSuccess() ? $batch->getData() : [];
		}

		if ($useOriginalUfNames)
		{
			$converter = Container::getInstance()->getOrmObjectConverter();
		}

		foreach ($items as $item)
		{
			$itemId = $item->getId();
			$result[$itemId] = $isSerializeSelectOnly
				? $itemConverter->toJsonForFields($item, $select, $personPhotos)
				: $itemConverter->toJson($item, $personPhotos);

			if ($useOriginalUfNames)
			{
				foreach ($result[$itemId] as $fieldName => $value)
				{
					if (str_starts_with($fieldName, 'uf'))
					{
						unset($result[$itemId][$fieldName]);
						$result[$itemId][$converter->convertFieldNameFromCamelCaseToUpperCase($fieldName)] = $value;
					}
				}
			}

			if ($isFmNeeded)
			{
				$result[$itemId]['fm'] = $this->getFm($item);
			}
		}

		$result = $this->withoutClosedSystemValues($factory, $items, $result);

		if ($isCheckSelect)
		{
			$select = array_flip($select);
			if (!$useOriginalUfNames)
			{
				$select = $this->convertKeysToCamelCase($select);
			}
			if ($isFmNeeded)
			{
				// fm is not an entity field: it is stored under this key whatever the naming mode
				$select['fm'] = true;
				if (isset($select[\Bitrix\Crm\Item::FIELD_NAME_ID]))
				{
					$select['id'] = true;
				}
			}

			foreach ($result as &$item)
			{
				$item = array_intersect_key($item, $select);
			}
		}

		return $result;
	}

	/**
	 * The serialized items without the values of the system fields closed to the reader, every item by the
	 * rule of its own pipeline (API-62). The answer speaks neither the keys of REST v3 nor those of REST 2.0:
	 * the canonical names go through the same converter the item is serialized with.
	 *
	 * @param \Bitrix\Crm\Item[] $items
	 * @param array<int, array<string, mixed>> $serialized
	 * @return array<int, array<string, mixed>>
	 */
	private function withoutClosedSystemValues(Service\Factory $factory, array $items, array $serialized): array
	{
		$entityTypeId = $factory->getEntityTypeId();
		if ($items === [] || !EntityType::isValid($entityTypeId))
		{
			return $serialized;
		}

		$readerId = (int)Container::getInstance()->getUserPermissions()->getUserId();
		$namesByCategory = (new LegacySurfaceGuard())->namesByCategory(
			EntityType::fromId($entityTypeId),
			null,
			$readerId,
			NameDictionary::Canonical,
		);
		$serialized = $this->withoutClosedSearchIndex($entityTypeId, $items, $serialized, $namesByCategory, $readerId);

		if ($namesByCategory === [])
		{
			return $serialized;
		}

		// The multifields stand under the single key `fm`: their closed types go by the same pipeline (API-30).
		$closedTypeIdsByCategory = $factory->isMultiFieldsEnabled()
			? ServiceLocator::getInstance()->get(MultifieldAvailability::class)->unavailableTypeIdsByCategory(
				EntityType::fromId($entityTypeId),
				null,
				(int)Container::getInstance()->getUserPermissions()->getUserId(),
			)
			: []
		;

		$keysByCategory = [];
		$keysOfAnyCategory = null;
		$closedTypeIdsOfAnyCategory = null;
		foreach ($items as $item)
		{
			$categoryId = $item->isCategoriesSupported() ? $item->getCategoryId() : null;
			if ($categoryId !== null && isset($namesByCategory[$categoryId]))
			{
				$keys = $keysByCategory[$categoryId] ??= $this->closedKeysOf($factory, $namesByCategory[$categoryId]);
				$closedTypeIds = $closedTypeIdsByCategory[$categoryId] ?? [];
			}
			else
			{
				// A pipeline outside the answer is not known to be open: the union of every pipeline goes.
				$keys = $keysOfAnyCategory ??= $this->closedKeysOf(
					$factory,
					array_merge(...array_values($namesByCategory)),
				);
				$closedTypeIds = $closedTypeIdsOfAnyCategory ??= array_merge(...array_values($closedTypeIdsByCategory));
			}

			$itemId = $item->getId();
			if ($keys !== [] && isset($serialized[$itemId]))
			{
				$serialized[$itemId] = array_diff_key($serialized[$itemId], $keys);
			}
			if ($closedTypeIds !== [] && is_array($serialized[$itemId]['fm'] ?? null))
			{
				$serialized[$itemId]['fm'] = array_values(array_filter(
					$serialized[$itemId]['fm'],
					static fn (array $value): bool => !in_array($value['typeId'] ?? null, $closedTypeIds, true),
				));
			}
		}

		return $serialized;
	}

	/**
	 * The search index of an item is made of its fields and of its clients: an item gives none of it to a reader
	 * any field of its own pipeline is closed to, or a field of a client the index of its type carries. A pipeline
	 * outside the answer is not known to be open: then any closed field of the type counts.
	 *
	 * @param \Bitrix\Crm\Item[] $items
	 * @param array<int, array<string, mixed>> $serialized
	 * @param array<int, list<string>> $namesByCategory
	 * @return array<int, array<string, mixed>>
	 */
	private function withoutClosedSearchIndex(
		int $entityTypeId,
		array $items,
		array $serialized,
		array $namesByCategory,
		int $readerId,
	): array
	{
		// The clients are asked about only for an item nothing of its own pipeline is closed in: the rules of the type
		// already read answer the rest.
		$closesAClient = null;
		$guard = new LegacyHistoryGuard();
		$closesAnyPipeline = array_filter($namesByCategory) !== [];
		foreach ($items as $item)
		{
			$categoryId = $item->isCategoriesSupported() ? $item->getCategoryId() : null;
			$isClosed = ($categoryId !== null && isset($namesByCategory[$categoryId]))
				? $namesByCategory[$categoryId] !== []
				: $closesAnyPipeline
			;
			$isClosed = $isClosed
				|| ($closesAClient ??= $guard->closesAClientInTheSearchIndexOf($entityTypeId, $readerId))
			;
			$itemId = $item->getId();
			if ($isClosed && isset($serialized[$itemId]))
			{
				unset(
					$serialized[$itemId]['searchContent'],
					$serialized[$itemId][EditorAdapter::SEARCH_INDEX_FIELD_NAME],
				);
			}
		}

		return $serialized;
	}

	/**
	 * The keys of the answer the closed fields take away: their own and the ones of the computed columns of the table
	 * standing over them - `dateCreateShort` tells the day of `createdTime` - the way the conditions and the sorting of
	 * the request are cut ({@see ListRequestSanitizer::sanitizeTableRequest()}).
	 *
	 * @param list<string> $names the canonical names of the closed fields
	 * @return array<string, true>
	 */
	private function closedKeysOf(Service\Factory $factory, array $names): array
	{
		if ($names === [])
		{
			return [];
		}

		$columns = [];
		foreach ($names as $name)
		{
			$columns[] = $factory->getEntityFieldNameByMap($name);
		}
		$computed = (new ListRequestSanitizer())->computedColumnNamesOver(
			$factory->getDataClass()::getEntity(),
			$columns,
		);

		return $this->camelCaseKeysOf([...$names, ...$computed]);
	}

	/**
	 * @param list<string> $names
	 * @return array<string, true>
	 */
	private function camelCaseKeysOf(array $names): array
	{
		return $names === [] ? [] : $this->convertKeysToCamelCase(array_fill_keys($names, true));
	}

	private function getMultiFields(): array
	{
		return [
			'EMAIL',
			'EMAIL_HOME',
			'EMAIL_WORK',
			'EMAIL_MAILING',
			'PHONE',
			'PHONE_MOBILE',
			'PHONE_WORK',
			'PHONE_MAILING',
			'IMOL',
		];
	}

	private function getMultiFieldsSelect(Service\Factory $factory): array
	{
		if (!$factory->isMultiFieldsEnabled())
		{
			return [];
		}

		return array_values(array_filter(
			$this->getMultiFields(),
			static fn(string $fieldName): bool => $factory->isFieldExists($fieldName),
		));
	}

	private function getFm(\Bitrix\Crm\Item $item): array
	{
		$multiFieldsCollection = $item->getFm();

		$multiFields = [];
		foreach ($multiFieldsCollection as $multiField)
		{
			$multiFields[] = [
				'id' => $multiField->getId(),
				'valueType' => $multiField->getValueType(),
				'value' => $multiField->getValue(),
				'typeId' => $multiField->getTypeId(),
			];
		}

		return $multiFields;
	}

	private function getFmValues(array $fields): array
	{
		$fmValues = [];
		if (isset($fields['fm']))
		{
			if (isset($fields['fm']['typeId']) && isset($fields['fm']['value']))
			{
				$typeId = $fields['fm']['typeId'];
				$value = $fields['fm']['value'];
				$fmValues[$typeId]['new']['VALUE'] = $value;
				if (isset($fields['fm']['valueType']))
				{
					$valueType = $fields['fm']['valueType'];
					$fmValues[$typeId]['new']['VALUE_TYPE'] = $valueType;
				}
			}

			foreach ($fields['fm'] as $id => $multiField)
			{
				if (!isset($multiField['typeId']) || !isset($multiField['value']))
				{
					continue;
				}

				$typeId = $multiField['typeId'];
				$fmValues[$typeId][$id]['VALUE'] = $multiField['value'];
				if (isset($multiField['valueType']))
				{
					$fmValues[$typeId][$id]['VALUE_TYPE'] = $multiField['valueType'];
				}
			}
		}

		return $fmValues;
	}

	private function setFm(\Bitrix\Crm\Item $item, array $fmValues): void
	{
		if ($fmValues && $item->hasField(\Bitrix\Crm\Item::FIELD_NAME_FM))
		{
			$fmCollection = $item->get(\Bitrix\Crm\Item::FIELD_NAME_FM);
			Assembler::updateCollectionByArray($fmCollection, $fmValues);
			$item->set(\Bitrix\Crm\Item::FIELD_NAME_FM, $fmCollection);
		}
	}

	private function convertFieldNamesToUpper(
		array $data,
		bool $useOriginalUfNames = false,
		bool $useFilterPrefix = false
	): array
	{
		$converter = Container::getInstance()->getOrmObjectConverter();

		if (!$useOriginalUfNames)
		{
			return $converter->convertKeysToUpperCase($data);
		}

		$result = [];
		foreach ($data as $fieldName => $fieldValue)
		{
			$filterCondition = (new \CSQLWhere())->MakeOperation($fieldName);
			$originalFieldName = $useFilterPrefix ? $filterCondition['FIELD'] : $fieldName;

			if (!str_starts_with($originalFieldName, 'UF_'))
			{
				$fieldName = $converter->convertFieldNameFromCamelCaseToUpperCase($fieldName);
			}

			$result[$fieldName] = (
				is_array($fieldValue)
					? $this->convertFieldNamesToUpper($fieldValue, $useOriginalUfNames)
					: $fieldValue
			);
		}

		return $result;
	}
}
