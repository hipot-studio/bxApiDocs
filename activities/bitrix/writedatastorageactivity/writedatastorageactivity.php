<?php

declare(strict_types=1);

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Activity\Dto\ContentBlock;
use Bitrix\Bizproc\Integration\AiAssistant\ActivityAiAutoDescriber;
use Bitrix\Bizproc\Internal\Entity\StorageItem\StorageItem;
use Bitrix\Bizproc\Public\Activity\Interface\ActivityContentBlockProviderInterface;
use Bitrix\Bizproc\Public\Activity\Interface\ContentBlockScopeConsumerInterface;
use Bitrix\Bizproc\Public\Activity\Interface\NodeFailureReporter;
use Bitrix\Bizproc\Public\Activity\ActivityControlsBuilder;
use Bitrix\Bizproc\Public\Activity\Mixins\NodeFailureReporting;
use Bitrix\Bizproc\Public\Command\StorageItem\AddStorageItemCommand;
use Bitrix\Bizproc\Public\Command\StorageItem\DeleteStorageItemCommand;
use Bitrix\Bizproc\Public\Command\StorageItem\StorageItemResult;
use Bitrix\Bizproc\Public\Command\StorageItem\UpdateStorageItemCommand;
use Bitrix\Bizproc\Public\Provider\StorageFieldProvider;
use Bitrix\Bizproc\Public\Provider\StorageItemProvider;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Application;
use Bitrix\Main\Result;
use Bitrix\Bizproc\Automation\Engine\ConditionGroup;
use Bitrix\Bizproc\Activity\BaseActivity;
use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Service\StorageField\FieldService;
use Bitrix\Bizproc\Internal\Service\StorageActivity\StorageActivityService;

/**
 * @property-write ?int StorageId
 * @property-write ?string StorageCode
 * @property-write ?array FieldValue
 * @property-write ?int Author
 * @property-write ?int ItemId
 * @property-write ?array DynamicFilterFields
 * @property-write ?string RewriteMode
 * @property-write ?string CompareField
 * @property-write ?string ExpectedCompareField
 * @property-write mixed ExpectedCompareValue
 * @property-read bool WriteSucceeded
 * @property-read bool WriteApplied
 * @property-write string IsExpanded
 */
class CBPWriteDataStorageActivity extends BaseActivity implements IBPConfigurableActivity, ActivityContentBlockProviderInterface, ContentBlockScopeConsumerInterface, NodeFailureReporter
{
	use \Bitrix\Bizproc\Activity\Mixins\EntityFilter;
	use NodeFailureReporting;

	private array $complexDocumentId = [];
	private const MODE_NEW_ITEM = 'newItem';
	private const MODE_MERGE_FIELDS = 'mergeFields';
	private const MODE_REWRITE_FIELDS = 'rewriteFields';
	private const MODE_REPLACE_IF_NEWER = 'replaceIfNewer';
	private const MODE_UPDATE_FIELDS = 'updateFields';
	private const CONDITIONAL_WRITE_LOCK_TIMEOUT = 10;
	private const FIELD_CONTROL_PREFIX = 'field_values_';
	private const FIELD_CONTROL_SUFFIX = '__bpctl';
	private bool $conditionalWriteApplied = false;

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = [
			'StorageId' => null,
			'StorageCode' => null,
			'FieldValue' => null,
			'Author' => null,
			'ItemId' => null,
			'DynamicFilterFields' => null,
			'RewriteMode' => null,
			'CompareField' => null,
			'ExpectedCompareField' => null,
			'ExpectedCompareValue' => null,
			'WriteSucceeded' => false,
			'WriteApplied' => false,
			'IsExpanded' => 'Y',
		];
		$this->setPropertiesTypes([
			'WriteSucceeded' => ['Type' => FieldType::BOOL],
			'WriteApplied' => ['Type' => FieldType::BOOL],
			'ItemId' => ['Type' => FieldType::INT],
		]);
	}

	protected static function getFileName(): string
	{
		return __FILE__;
	}

	public function execute()
	{
		$this->WriteSucceeded = false;
		$this->WriteApplied = false;
		$this->conditionalWriteApplied = false;
		$fieldValue = $this->FieldValue;
		$rewriteMode = $this->RewriteMode ?? self::MODE_NEW_ITEM;
		if (!StorageActivityService::hasNodeStorageReference(
			$this->getRawProperty('StorageId'),
			$this->StorageId,
			$this->StorageCode,
		))
		{
			$this->failWithMessage('BIZPROC_WRITE_DATA_ACTIVITY_WRONG_STORAGE_ID');

			return CBPActivityExecutionStatus::Closed;
		}
		if (\CBPHelper::isEmptyValue($fieldValue))
		{
			$this->failWithMessage('BIZPROC_WRITE_DATA_ACTIVITY_WRONG_FIELD_VALUE');

			return CBPActivityExecutionStatus::Closed;
		}
		$this->setComplexDocumentId($this->getDocumentId());
		$authorId = CBPHelper::extractFirstUser($this->Author, $this->getComplexDocumentId());
		if ((int)$authorId <= 0)
		{
			$this->failWithMessage('BIZPROC_WRITE_DATA_ACTIVITY_AUTHOR_NOT_FOUND');

			return CBPActivityExecutionStatus::Closed;
		}

		if (!$this->findStorageTypeId())
		{
			$this->failWithMessage('BIZPROC_WRITE_DATA_ACTIVITY_STORAGE_NOT_FOUND');

			return CBPActivityExecutionStatus::Closed;
		}

		$storageFields = self::getStorageFields((int)$this->StorageId);
		$storageFieldMap = array_column($storageFields, null, 'FieldName');
		$fieldsData = $this->filterStorageFields($storageFieldMap, $fieldValue);
		if ($rewriteMode === self::MODE_REPLACE_IF_NEWER)
		{
			$saveResult = $this->replaceIfNewer($fieldsData, $authorId, $storageFieldMap);
			$this->finalizeConditionalWrite($saveResult);
			if (!$saveResult->isSuccess())
			{
				$this->fail($saveResult->getErrors()[0]);
			}

			return CBPActivityExecutionStatus::Closed;
		}

		$this->ItemId = $this->findStorageItemId();
		$itemId = (int)$this->ItemId;
		if (
			in_array($rewriteMode, [self::MODE_MERGE_FIELDS, self::MODE_REWRITE_FIELDS, self::MODE_UPDATE_FIELDS], true)
			&& $itemId <= 0
		)
		{
			$this->failWithMessage('BIZPROC_WRITE_DATA_ACTIVITY_WRONG_ITEM_ID');

			return CBPActivityExecutionStatus::Closed;
		}

		$saveResult = match ($rewriteMode)
		{
			self::MODE_NEW_ITEM => $this->createNewStorageItem($fieldsData, $authorId),
			self::MODE_MERGE_FIELDS => $this->updateStorageItem($fieldsData, $authorId, $storageFieldMap),
			self::MODE_REWRITE_FIELDS => $this->updateStorageItem($fieldsData, $authorId, $storageFieldMap, false),
			self::MODE_UPDATE_FIELDS => $this->updateSelectedFields(
				$this->filterProvidedStorageFields($storageFieldMap, $fieldValue),
				$authorId,
				$storageFieldMap,
			),
			default => $this->handleUnknownRewriteMode($rewriteMode)
		};
		if (!$saveResult->isSuccess())
		{
			$this->fail($saveResult->getErrors()[0]);
		}
		if ($rewriteMode === self::MODE_UPDATE_FIELDS && $this->hasExpectedCompareValue())
		{
			$this->finalizeConditionalWrite($saveResult);
		}
		else
		{
			$this->WriteSucceeded = $saveResult->isSuccess();
			$this->WriteApplied = $this->WriteSucceeded;
		}

		return CBPActivityExecutionStatus::Closed;
	}

	private function failWithMessage(string $messageId): void
	{
		$this->fail(new \Bitrix\Main\Error(Loc::getMessage($messageId) ?? '', $messageId));
	}

	protected function getShownFailureCodes(): array
	{
		return [
			'BIZPROC_WRITE_DATA_ACTIVITY_WRONG_STORAGE_ID',
			'BIZPROC_WRITE_DATA_ACTIVITY_WRONG_FIELD_VALUE',
			'BIZPROC_WRITE_DATA_ACTIVITY_AUTHOR_NOT_FOUND',
			'BIZPROC_WRITE_DATA_ACTIVITY_STORAGE_NOT_FOUND',
			'BIZPROC_WRITE_DATA_ACTIVITY_WRONG_ITEM_ID',
		];
	}

	protected function getFailureMessage(): string
	{
		return Loc::getMessage('BIZPROC_WRITE_DATA_ACTIVITY_NODE_WRITE_FAILED') ?? 'Could not write data to storage';
	}

	/**
	 * Settles StorageId on the storage the node writes to and tells whether there is one.
	 *
	 * A persisted id - or an expression giving one - is kept as it is, so a node running again in a loop
	 * evaluates it anew. A storage named by a code is resolved and written into StorageId, while a miss
	 * leaves the property untouched: a dynamic code the unified designer stores under StorageId survives
	 * for the next pass, and the cast of such a code to INT is never taken for a storage id.
	 */
	private function findStorageTypeId(): bool
	{
		$templateStorageId = $this->getRawProperty('StorageId');
		if (
			StorageActivityService::extractDynamicStorageCode($templateStorageId) === null
			&& StorageActivityService::isPersistedStorageId($this->StorageId)
			&& (int)$this->StorageId > 0
		)
		{
			return true;
		}

		$resolved = StorageActivityService::resolveNodeStorageId(
			$templateStorageId,
			$this->StorageId,
			$this->StorageCode,
		);
		if ($resolved <= 0)
		{
			return false;
		}

		$this->StorageId = $resolved;

		return true;
	}

	private function createNewStorageItem(array $fieldsData, int $author): Result
	{
		[, , $documentId] = $this->getComplexDocumentId();
		$templateId = $this->getWorkflowTemplateId();
		$workflowId = $this->getWorkflowInstanceId();

		$item = (new StorageItem())
			->setDocumentId($documentId)
			->setWorkflowId($workflowId)
			->setTemplateId($templateId)
			->setValueFields($fieldsData);

		$addItemCommand = new AddStorageItemCommand(
			createdBy: $author,
			storageTypeId: (int)$this->StorageId,
			storageItem: $item
		);

		$result = $addItemCommand->run();
		if ($result instanceof StorageItemResult && $result->getStorageItem() !== null)
		{
			$this->ItemId = (int)$result->getStorageItem()->getId();
		}

		return $result;
	}

	private function replaceIfNewer(array $fieldsData, int $authorId, array $storageFieldMap): Result
	{
		$compareField = trim((string)$this->CompareField);
		if ($compareField === '' || !isset($storageFieldMap[$compareField]))
		{
			return (new Result())->addError(new \Bitrix\Main\Error('The storage comparison field is invalid.'));
		}

		$filter = $this->buildStorageFilter();
		if ($filter === null)
		{
			return (new Result())->addError(new \Bitrix\Main\Error('The storage identity filter is invalid.'));
		}

		$connection = Application::getConnection();
		$lockName = $this->buildIdentityLockName($filter);
		if (!$connection->lock($lockName, self::CONDITIONAL_WRITE_LOCK_TIMEOUT))
		{
			return (new Result())->addError(new \Bitrix\Main\Error('The storage record is busy.'));
		}

		try
		{
			$items = $this->findMatchingStorageItems($filter);
			$current = $this->findNewestItem($items, $compareField);
			if ($current === null)
			{
				$result = $this->createNewStorageItem($fieldsData, $authorId);
				$this->conditionalWriteApplied = $result->isSuccess();

				return $result;
			}

			$this->ItemId = (int)$current->getId();
			$saveResult = new Result();
			if ($this->canReplace($current->getValueFields(), $fieldsData, $compareField))
			{
				$saveResult = $this->updateStorageItem($fieldsData, $authorId, $storageFieldMap, false);
				$this->conditionalWriteApplied = $saveResult->isSuccess();
			}

			if ($saveResult->isSuccess())
			{
				$duplicateIds = [];
				foreach ($items as $item)
				{
					if ((int)$item->getId() !== (int)$this->ItemId)
					{
						$duplicateIds[] = (int)$item->getId();
					}
				}
				if ($duplicateIds !== [])
				{
					$deleteResult = (new DeleteStorageItemCommand($duplicateIds))->run();
					if (!$deleteResult->isSuccess())
					{
						return $deleteResult;
					}
				}
			}

			return $saveResult;
		}
		finally
		{
			$connection->unlock($lockName);
		}
	}

	/** The storage converters read the serialized date together with its offset and do not read a date object. */
	protected function isDateFilterValueObject(): bool
	{
		return false;
	}

	private function buildStorageFilter(): ?array
	{
		$conditionGroup = new ConditionGroup((array)($this->DynamicFilterFields ?? []));
		$documentType = \Bitrix\Bizproc\Public\Entity\Document\Workflow::getComplexType();
		$fieldsMap = StorageActivityService::getFilteringFieldsMap((int)$this->StorageId);
		$filter = $this->getOrmFilter($conditionGroup, $documentType, $fieldsMap);

		return $this->isOrmFilterValid() && !StorageActivityService::isOrmFilterEmpty($filter) ? $filter : null;
	}

	private function findMatchingStorageItems(array $filter): array
	{
		$collection = (new StorageItemProvider((int)$this->StorageId))->getItems([
			'filter' => $filter,
			'select' => ['*'],
			'order' => ['ID' => 'DESC'],
			'limit' => 500,
		]);

		return $collection === null ? [] : iterator_to_array($collection);
	}

	private function findNewestItem(array $items, string $compareField): ?StorageItem
	{
		$newest = null;
		$newestTimestamp = PHP_INT_MIN;
		foreach ($items as $item)
		{
			$timestamp = $this->timestamp($item->getValueField($compareField));
			if (
				$timestamp > $newestTimestamp
				|| ($timestamp === $newestTimestamp && (int)$item->getId() > (int)($newest?->getId() ?? 0))
			)
			{
				$newest = $item;
				$newestTimestamp = $timestamp;
			}
		}

		return $newest;
	}

	private function timestamp(mixed $value): int
	{
		if (is_int($value) || (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1))
		{
			return (int)$value;
		}
		if ($value instanceof \Bitrix\Bizproc\BaseType\Value\Date)
		{
			return $value->getTimestamp();
		}
		if ($value instanceof \Bitrix\Main\Type\DateTime)
		{
			return $value->getTimestamp();
		}

		$timestamp = strtotime((string)$value);

		return $timestamp === false ? PHP_INT_MIN : $timestamp;
	}

	private function canReplace(array $current, array $incoming, string $compareField): bool
	{
		$incomingTimestamp = $this->timestamp($incoming[$compareField] ?? null);
		$currentTimestamp = $this->timestamp($current[$compareField] ?? null);

		return $incomingTimestamp >= $currentTimestamp;
	}

	private function matchesExpectedCompareValue(array $current, string $compareField, mixed $expectedValue): bool
	{
		return $this->timestamp($current[$compareField] ?? null) === $this->timestamp($expectedValue);
	}

	private function finalizeConditionalWrite(Result $result): void
	{
		$this->WriteApplied = $result->isSuccess() && $this->conditionalWriteApplied;
		$this->WriteSucceeded = $this->WriteApplied;
	}

	private function updateStorageItem(
		array $fieldsData,
		int $authorId,
		array $storageFields,
		bool $mergeMode = true
	): Result
	{
		[, , $documentId] = $this->getComplexDocumentId();
		$templateId = $this->getWorkflowTemplateId();
		$workflowId = $this->getWorkflowInstanceId();
		$storageId = (int)$this->StorageId;
		$existingItem = $this->findStorageItem();

		if (!$existingItem)
		{
			$result = new Result();
			$itemId = (int)$this->ItemId;
			$result->addError(new \Bitrix\Main\Error(
				Loc::getMessage('BIZPROC_WRITE_DATA_ACTIVITY_ITEM_NOT_FOUND', [
					'#ITEM_ID#' => $itemId,
				]) ?: "Item not found for update: {$itemId}"
			));

			return $result;
		}

		$existingItem
			->setDocumentId($documentId)
			->setWorkflowId($workflowId)
			->setTemplateId($templateId)
		;

		if ($mergeMode)
		{
			$currentData = $existingItem->getValueFields();
			$result = $currentData;
			foreach ($currentData as $key => $value)
			{
				if (!array_key_exists($key, $fieldsData))
				{
					continue;
				}

				$newValue = $fieldsData[$key];

				if ($value === null || $value === '')
				{
					// fill empty value with new data
					$result[$key] = $newValue;
				}
				elseif ($storageFields[$key]['Multiple'])
				{
					// Append new elements to the array
					$value = is_array($value) ? $value : [$value];
					$newValue = is_array($newValue) ? $newValue : [$newValue];
					$merged = array_merge($value, $newValue);
					$result[$key] = array_values(array_filter($merged, static fn($v) => $v !== null && $v !== ''));
				}
				//in other cases keep the current data
			}

			$existingItem->setValueFields($result);
		}
		else
		{
			$existingItem->setValueFields($fieldsData);
		}

		$updateItemCommand = new UpdateStorageItemCommand(
			updatedBy: $authorId,
			storageTypeId: $storageId,
			storageItem: $existingItem
		);

		return $updateItemCommand->run();
	}

	private function updateSelectedFields(array $fieldsData, int $authorId, array $storageFieldMap): Result
	{
		$connection = Application::getConnection();
		$expectedCompareField = trim((string)$this->ExpectedCompareField);
		$filter = null;
		if ($expectedCompareField !== '')
		{
			if (!isset($storageFieldMap[$expectedCompareField]))
			{
				return (new Result())->addError(new \Bitrix\Main\Error('The expected comparison field is invalid.'));
			}
			$filter = $this->buildStorageFilter();
			if ($filter === null)
			{
				return (new Result())->addError(new \Bitrix\Main\Error('The storage identity filter is invalid.'));
			}
		}

		$lockName = $filter === null
			? 'bizproc-storage-item:' . (int)$this->StorageId . ':' . (int)$this->ItemId
			: $this->buildIdentityLockName($filter)
		;
		if (!$connection->lock($lockName, self::CONDITIONAL_WRITE_LOCK_TIMEOUT))
		{
			return (new Result())->addError(new \Bitrix\Main\Error('The storage record is busy.'));
		}

		try
		{
			$existingItem = $this->findStorageItem();
			if ($existingItem === null)
			{
				return (new Result())->addError(new \Bitrix\Main\Error('The storage item was not found.'));
			}
			if ($expectedCompareField !== '')
			{
				$current = $this->findNewestItem($this->findMatchingStorageItems($filter), $expectedCompareField);
				if (
					$current === null
					|| (int)$current->getId() !== (int)$existingItem->getId()
					|| !$this->matchesExpectedCompareValue(
						$current->getValueFields(),
						$expectedCompareField,
						$this->ExpectedCompareValue,
					)
				)
				{
					return new Result();
				}
			}

			$currentData = $existingItem->getValueFields();
			foreach ($fieldsData as $field => $value)
			{
				$currentData[$field] = $value;
			}
			$existingItem
				->setValueFields($currentData)
				->setDocumentId($this->getComplexDocumentId()[2])
				->setWorkflowId($this->getWorkflowInstanceId())
				->setTemplateId($this->getWorkflowTemplateId())
			;

			$result = (new UpdateStorageItemCommand(
				updatedBy: $authorId,
				storageTypeId: (int)$this->StorageId,
				storageItem: $existingItem,
			))->run();
			if ($expectedCompareField !== '')
			{
				$this->conditionalWriteApplied = $result->isSuccess();
			}

			return $result;
		}
		finally
		{
			$connection->unlock($lockName);
		}
	}

	private function hasExpectedCompareValue(): bool
	{
		return trim((string)$this->ExpectedCompareField) !== '';
	}

	private function buildIdentityLockName(array $filter): string
	{
		return 'bizproc-storage-write:' . (int)$this->StorageId . ':' . hash('sha256', serialize($filter));
	}

	private function findStorageItem(): ?StorageItem
	{
		return (new StorageItemProvider((int)$this->StorageId))->getById((int)$this->ItemId);
	}

	private function handleUnknownRewriteMode(string $mode): Result
	{
		$result = new Result();
		$result->addError(new \Bitrix\Main\Error(
			Loc::getMessage('BIZPROC_WRITE_DATA_ACTIVITY_UNKNOWN_MODE', [
				'#MODE#' => $mode
			]) ?: "Unknown rewrite mode: {$mode}"
		));

		return $result;
	}

	private function filterStorageFields(array $storageFieldMap, array $fieldValue): array
	{
		$storageFieldMap = array_filter(
			$storageFieldMap,
			static fn (array $field): bool => ($field['Type'] ?? null) !== FieldType::FILE,
		);
		$allowedFieldNames = array_column($storageFieldMap, 'FieldName');
		$allowedFieldsMap = array_flip($allowedFieldNames);
		$mapFieldNameToType = array_column($storageFieldMap, 'Type', 'FieldName');
		$storageFields = array_fill_keys($allowedFieldNames, null);

		foreach ($fieldValue as $field => $value)
		{
			$targetField = $this->findTargetField($field, $allowedFieldsMap);
			if ($targetField)
			{
				$fieldType = $mapFieldNameToType[$targetField] ?? '';
				$storageFields[$targetField] = $this->convertDateValue($value, $fieldType);
			}
		}

		return $storageFields;
	}

	private function filterProvidedStorageFields(array $storageFieldMap, array $fieldValue): array
	{
		$filtered = [];
		foreach ($fieldValue as $field => $value)
		{
			if (!isset($storageFieldMap[$field]))
			{
				continue;
			}
			$filtered[$field] = $this->convertDateValue($value, (string)$storageFieldMap[$field]['Type']);
		}

		return $filtered;
	}

	private function findTargetField(string $field, array $allowedFieldsMap): ?string
	{
		if (isset($allowedFieldsMap[$field]))
		{
			return $field;
		}

		if (static::isExpression($field))
		{
			$parsedField = $this->parseValue($field);
			if (isset($allowedFieldsMap[$parsedField]))
			{
				return $parsedField;
			}
		}

		return null;
	}

	private function convertDateValue(mixed $value, string $fieldType): mixed
	{
		if ($fieldType === 'datetime' && $value instanceof \Bitrix\Bizproc\BaseType\Value\Date)
		{
			return new \Bitrix\Bizproc\BaseType\Value\DateTime($value->getTimestamp(), $value->getOffset());
		}

		return $value;
	}

	public static function getPropertiesDialogMap(?PropertiesDialog $dialog = null): array
	{
		$context = [];
		if ($dialog !== null)
		{
			$context = ['Properties' => $dialog->getCurrentValues()];
		}

		return static::getPropertiesMap([], $context);
	}

	protected static function getFilteringFieldsMap($storageId): array
	{
		$supportedFields = [
			'ID',
			'CODE',
			'WORKFLOW_ID',
			'DOCUMENT_ID',
			'TEMPLATE_ID',
			'CREATED_BY',
			'CREATED_TIME',
		];

		$map = [];
		$fieldService = new FieldService((int)$storageId);
		$fields = $fieldService->getEntityFields();

		foreach ($fields as $key => $field)
		{
			if (in_array($field['ID'], $supportedFields, true))
			{
				$type = $field['TYPE'];
				if ($type === 'integer')
				{
					$type = FieldType::INT;
				}

				$map[$field['ID']] = [
					'Id' => $field['ID'],
					'Name' => $field['NAME'],
					'Type' => $type,
					'Expression' => "{{{$field['NAME']}}}",
					'SystemExpression' => "{=Storage:{$field['ID']}}",
					'Options' => null,
					'Settings' => null,
					'Multiple' => false,
				];
			}
		}

		return $map;
	}


	protected function findStorageItemId(): int
	{
		if (!$this->StorageId)
		{
			$this->findStorageTypeId();
		}

		$conditionGroup = new ConditionGroup((array)($this->DynamicFilterFields ?? []));
		$provider = new StorageItemProvider((int)$this->StorageId);

		$documentType = \Bitrix\Bizproc\Public\Entity\Document\Workflow::getComplexType();
		$fieldsMap = StorageActivityService::getFilteringFieldsMap((int)$this->StorageId);
		$filter = $this->getOrmFilter($conditionGroup, $documentType, $fieldsMap);
		if (!$this->isOrmFilterValid() || StorageActivityService::isOrmFilterEmpty($filter))
		{
			return 0;
		}

		$item = $provider->getItems([
			'filter' => $filter,
			'select' => ['ID'],
			'order' => ['ID' => 'DESC'],
			'limit' => 1,
		])?->getFirstCollectionItem();

		return $item ? $item->getId() : 0;
	}

	protected static function getPropertiesMap(array $documentType, array $context = []): array
	{
		$dynamicFilterFields = $context['Properties']['DynamicFilterFields'] ?? null;
		$properties = $context['Properties'] ?? [];
		$filteringFieldsMap = [];
		$writeFieldsMap = [];
		if (($context[ActivityAiAutoDescriber::CONTEXT_AI_DESCRIPTION] ?? false) !== true)
		{
			// Only the manual CUSTOM controls need the full storage catalog and their display maps.
			$storageId = StorageActivityService::resolveStorageId(
				isset($properties['StorageId']) ? (int)$properties['StorageId'] : null,
				\CBPHelper::stringify($properties['StorageCode'] ?? ''),
			);
			$storages = StorageActivityService::getStorageTypes();
			$storageIds = array_map('intval', array_keys($storages));
			$filteringFields = StorageActivityService::getFilteringFieldsMapByStorageIds($storageIds);
			$filteringFieldsMap = [0 => array_values(StorageActivityService::getFilteringFieldsMap(0))];
			foreach ($storages as $id => $title)
			{
				$filteringFieldsMap[$id] = array_values($filteringFields[$id] ?? []);
			}
			if ($storageId > 0)
			{
				$writeFieldsMap[$storageId] = self::getStorageFields($storageId);
			}
		}
		$currentFieldValues = self::resolveCurrentFieldValues($properties);

		return [
			'Author' => [
				'Name' => Loc::getMessage('BIZPROC_WRITE_DATA_ACTIVITY_RECORD_AUTHOR'),
				'FieldName' => 'Author',
				'Type' => FieldType::USER,
				'Required' => true,
				'AllowSelection' => true,
			],
			'StorageId' => [
				'Name' => Loc::getMessage('BIZPROC_WRITE_DATA_ACTIVITY_SELECT_STORAGE'),
				'FieldName' => 'storage_id',
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => [
					'entity' => ['id' => 'bizproc-storage'],
					// The renderer of the node takes the dialog of the server by its id.
					ActivityControlsBuilder::KEEP_SERVER_RENDERING_SETTING => true,
					'dialogOptions' => [
						'width' => 445,
						'height' => 300,
					],
				],
				'Required' => false,
				'RequiredMark' => true,
				'AllowSelection' => false,
			],
			'StorageCode' => [
				'Name' => '',
				'Description' => Loc::getMessage('BIZPROC_WRITE_DATA_ACTIVITY_STORAGE_CODE'),
				'FieldName' => 'StorageCode',
				'Type' => FieldType::STRING,
				'Required' => false,
				'Hidden' => true,
			],
			'RewriteMode' => [
				'Name' => Loc::getMessage('BIZPROC_WRITE_DATA_ACTIVITY_RECORD_MODE'),
				'FieldName' => 'RewriteMode',
				'Type' => FieldType::SELECT,
				'Required' => true,
				'AllowSelection' => false,
				'Options' => [
					self::MODE_NEW_ITEM => Loc::getMessage('BIZPROC_WRITE_DATA_ACTIVITY_NEW_ITEM'),
					self::MODE_MERGE_FIELDS => Loc::getMessage('BIZPROC_WRITE_DATA_ACTIVITY_MERGE_FIELDS'),
					self::MODE_REWRITE_FIELDS => Loc::getMessage('BIZPROC_WRITE_DATA_ACTIVITY_REWRITE_FIELDS'),
				],
				'Default' => self::MODE_NEW_ITEM,
			],
			'DynamicFilterFields' => [
				'Name' => Loc::getMessage('BIZPROC_WRITE_DATA_ACTIVITY_FILTER_FIELDS_PROPERTY'),
				'Visibility' => [
					'Inputs' => [
						'StorageId' => ['Kind' => 'id', 'FieldName' => 'storage_id', 'Default' => 0],
						'StorageCode' => ['Kind' => 'string', 'FieldName' => 'StorageCode', 'Default' => ''],
						'RewriteMode' => [
							'Kind' => 'enum',
							'FieldName' => 'RewriteMode',
							'Default' => self::MODE_NEW_ITEM,
							'Allowed' => [self::MODE_NEW_ITEM, self::MODE_MERGE_FIELDS, self::MODE_REWRITE_FIELDS],
						],
					],
					'When' => [
						'all' => [
							['any' => [
								['Property' => 'StorageId', 'Op' => 'selected'],
								['Property' => 'StorageCode', 'Op' => 'selected'],
							]],
							[
								'Property' => 'RewriteMode',
								'Op' => 'in',
								'Values' => [self::MODE_MERGE_FIELDS, self::MODE_REWRITE_FIELDS],
							],
						],
					],
					'History' => true,
				],
				'ShowFieldLabel' => false,
				'FieldName' => 'filter_fields',
				'Type' => FieldType::CUSTOM,
				'Required' => false,
				'AllowSelection' => true,
				'CustomType' => 'filterFields',
				'Options' => [
					'documentType' => \Bitrix\Bizproc\Public\Entity\Document\Workflow::getComplexType(),
					'filteringFieldsPrefix' => 'filter_fields_',
					'filterFieldsMap' => $filteringFieldsMap,
					'conditions' => $dynamicFilterFields,
					'headCaption' => Loc::getMessage('BIZPROC_WRITE_DATA_ACTIVITY_FILTER_FIELDS_PROPERTY'),
					'collapsedCaption' => Loc::getMessage('BIZPROC_WRITE_DATA_ACTIVITY_FILTER_FIELDS_COLLAPSED_TEXT'),
				],
			],
			'WriteFields' => [
				'Name' => Loc::getMessage('BIZPROC_WRITE_DATA_ACTIVITY_WRITE_FIELDS_PROPERTY'),
				'HistoryProperties' => ['Fields'],
				'ShowFieldLabel' => false,
				'FieldName' => 'write_fields',
				'Type' => FieldType::CUSTOM,
				'Required' => false,
				'RequiredMark' => true,
				'AllowSelection' => true,
				'CustomType' => 'writeFields',
				'Options' => [
					'documentType' => \Bitrix\Bizproc\Public\Entity\Document\Workflow::getComplexType(),
					'writeFieldsMap' => $writeFieldsMap,
					'currentFieldValues' => $currentFieldValues,
					'addFieldCaption' => Loc::getMessage('BIZPROC_WRITE_DATA_ACTIVITY_FIELDS_ADD_FIELD'),
					'newFieldCaption' => Loc::getMessage('BIZPROC_WRITE_DATA_ACTIVITY_CREATE_NEW_FIELD'),
					'newStorageCaption' => Loc::getMessage('BIZPROC_WRITE_DATA_ACTIVITY_CREATE_NEW_STORAGE'),
				],
			],
			'Fields' => [
				'Name' => Loc::getMessage('BIZPROC_WRITE_DATA_ACTIVITY_WRITE_FIELDS_PROPERTY'),
				'FieldName' => 'Fields',
				'Type' => FieldType::SELECT,
				'Required' => false,
				'AllowSelection' => false,
				'Hidden' => true,
			],
			'IsExpanded' => [
				'Name' => '',
				'FieldName' => 'is_expanded',
				'Type' => FieldType::STRING,
				'Required' => false,
				'AllowSelection' => false,
				'Hidden' => true,
				'Default' => 'Y',
			],
		];
	}

	/**
	 * The values the dialog draws its controls with. `Fields` is the display form the dialog itself writes, so
	 * it is preferred; a block an agent authored carries none, and then the values are read back off the very
	 * map the node executes. Without that fallback such a block would open empty and a manual save would wipe
	 * the values it was built with.
	 *
	 * @return array<string, mixed>
	 */
	private static function resolveCurrentFieldValues(array $properties): array
	{
		if (isset($properties['Fields']) && is_array($properties['Fields']))
		{
			return array_column($properties['Fields'], 'Value', 'FieldName');
		}

		return isset($properties['FieldValue']) && is_array($properties['FieldValue'])
			? $properties['FieldValue']
			: []
		;
	}

	public static function getAiPassthroughSettingNames(array $documentType): array
	{
		// Persisted but not typable via getPropertiesMap(): per-storage field->value maps (FieldValue, Fields)
		// and the CUSTOM filter tree.
		return [
			'FieldValue',
			'Fields',
			'DynamicFilterFields',
			'CompareField',
			'ExpectedCompareField',
			'ExpectedCompareValue',
			'ItemId',
		];
	}

	protected static function extractPropertiesValues(PropertiesDialog $dialog, array $fieldsMap): Result
	{
		$simpleMap = $fieldsMap;
		unset($simpleMap['DynamicFilterFields'], $simpleMap['WriteFields'], $simpleMap['Fields']);
		$result = parent::extractPropertiesValues($dialog, $simpleMap);

		if (!$result->isSuccess())
		{
			return $result;
		}

		$currentValues = $result->getData();
		$formValues = $dialog->getCurrentValues();

		$currentValues['DynamicFilterFields'] = static::extractFilterFromProperties($dialog, $fieldsMap)->getData();

		$fieldKeys = static::normalizeFieldKeys($formValues['field_keys'] ?? null);

		if (!empty($fieldKeys))
		{
			$currentValues['Fields'] = self::extractFlatFieldValues($fieldKeys, $dialog, $currentValues);
		}
		else
		{
			$errors = [];
			$fallbackValues = $formValues;
			$fallbackValues['StorageId'] = StorageActivityService::resolveStorageId(
				isset($currentValues['StorageId']) ? (int)$currentValues['StorageId'] : null,
				(string)($currentValues['StorageCode'] ?? ''),
			);
			$currentValues['Fields'] = self::getStorageFieldValues(
				$dialog->getDocumentType(),
				$fallbackValues,
				$errors,
				static::getDocumentService(),
			);
		}

		$currentValues['FieldValue'] = array_column($currentValues['Fields'], 'Value', 'FieldName');

		$result->setData($currentValues);

		return $result;
	}

	public static function getContentBlock(array $properties, ?\Bitrix\Bizproc\Activity\Dto\ContentBlockContext $context = null): ?ContentBlock
	{
		return StorageActivityService::getContentBlock($properties, $context);
	}

	public static function getScopeConsumption(): array
	{
		return StorageActivityService::getScopeConsumption();
	}

	private static function normalizeFieldKeys(mixed $fieldKeys): array
	{
		if (!is_array($fieldKeys))
		{
			return [];
		}

		$result = [];
		foreach ($fieldKeys as $key)
		{
			if (is_string($key) && $key !== '' && !isset($result[$key]))
			{
				$result[$key] = $key;
			}
		}

		return array_values($result);
	}

	private static function extractFlatFieldValues(
		array $fieldKeys,
		PropertiesDialog $dialog,
		array $currentValues,
	): array
	{
		$resolvedStorageId = StorageActivityService::resolveStorageId(
			isset($currentValues['StorageId']) ? (int)$currentValues['StorageId'] : null,
			(string)($currentValues['StorageCode'] ?? ''),
		);

		$storageFieldMap = $resolvedStorageId > 0
			? array_column(self::getStorageFields($resolvedStorageId), null, 'FieldName')
			: []
		;

		$documentType = $dialog->getDocumentType();
		$formValues = $dialog->getCurrentValues();
		$documentService = static::getDocumentService();
		$fields = [];

		foreach ($fieldKeys as $fieldName)
		{
			$controlName = self::FIELD_CONTROL_PREFIX . $fieldName . self::FIELD_CONTROL_SUFFIX;

			if (isset($storageFieldMap[$fieldName]))
			{
				$fieldProperties = $storageFieldMap[$fieldName];
				$typeObject = $documentService->getFieldTypeObject($documentType, $fieldProperties);

				if ($typeObject)
				{
					$value = $typeObject->extractValue(
						['Field' => $controlName],
						$formValues,
					);

					$prop = $typeObject->getProperty();
					$prop['FieldName'] = $fieldName;
					$prop['Value'] = $value;
					$fields[$fieldName] = $prop;

					continue;
				}
			}

			$fields[$fieldName] = [
				'FieldName' => $fieldName,
				'Value' => self::readRawFieldValue($controlName, $formValues),
			];
		}

		return $fields;
	}

	private static function readRawFieldValue(string $controlName, array $formValues): mixed
	{
		$value = $formValues[$controlName] ?? null;

		if (CBPHelper::isEmptyValue($value))
		{
			$text = $formValues[$controlName . '_text'] ?? null;
			if (is_string($text) && \CBPActivity::isExpression($text))
			{
				return $text;
			}
		}

		return $value;
	}

	public static function validateProperties(
		$arTestProperties = [],
		?CBPWorkflowTemplateUser $user = null
	): array
	{
		$errors = [];

		$fieldsMap = static::getPropertiesMap([], ['Properties' => $arTestProperties]);
		foreach ($fieldsMap as $propertyKey => $fieldProperties)
		{
			if (
				array_key_exists('Required', $fieldProperties)
				&& CBPHelper::getBool($fieldProperties['Required'])
				&& CBPHelper::isEmptyValue($arTestProperties[$propertyKey] ?? null)
			)
			{
				$errors[] = [
					'code' => 'NotExist',
					'parameter' => $propertyKey,
					'message' => Loc::getMessage(
						'BIZPROC_WRITE_DATA_ACTIVITY_NOT_EXIST',
						['#PROPERTY#' => $fieldProperties['Name']]
					),
				];
			}
		}

		$hasStorage =
			!CBPHelper::isEmptyValue($arTestProperties['StorageId'] ?? null)
			|| !CBPHelper::isEmptyValue($arTestProperties['StorageCode'] ?? null)
		;
		if (!$hasStorage)
		{
			$errors[] = [
				'code' => 'NotExist',
				'parameter' => 'StorageId',
				'message' => Loc::getMessage('BIZPROC_WRITE_DATA_ACTIVITY_EMPTY_STORAGE_ID_OR_CODE'),
			];

			return $errors;
		}

		$fields = $arTestProperties['Fields'] ?? [];
		$fieldValues = is_array($fields) ? array_column($fields, 'Value') : [];
		if (!CBPHelper::isEmptyValue($fieldValues))
		{
			foreach ($fields as $fieldName => $field)
			{
				if (
					array_key_exists('Required', $field)
					&& CBPHelper::getBool($field['Required'])
					&& CBPHelper::isEmptyValue($field['Value'])
				)
				{
					$errors[] = [
						'code' => 'NotExist',
						'parameter' => $fieldName,
						'message' => Loc::getMessage(
							'BIZPROC_WRITE_DATA_ACTIVITY_NOT_EXIST',
							['#PROPERTY#' => $field['Name']]
						),
					];
				}
			}
		}
		elseif (CBPHelper::isEmptyValue($arTestProperties['FieldValue'] ?? null))
		{
			// The display form is the dialog's; what the node executes is the value map, and a block built
			// without the dialog carries only that one. Demanding the display form of it would refuse a
			// template that writes exactly what it says it writes.
			$errors[] = [
				'code' => 'NotExist',
				'parameter' => 'Fields',
				'message' => Loc::getMessage('BIZPROC_WRITE_DATA_ACTIVITY_FIELDS_NOT_EXIST'),
			];
		}

		return $errors;
	}

	private static function getStorageFieldValues(
		array $documentType,
		array $currentValues,
		array &$errors,
		CBPDocumentService $documentService,
	): array
	{
		$storageId = $currentValues['StorageId'] ?? null;
		if (!$storageId)
		{
			return [];
		}

		$fields = [];
		$fieldMap = self::getStorageFields((int)$storageId);
		foreach ($fieldMap as $fieldProperties)
		{
			$field = $documentService->getFieldTypeObject($documentType, $fieldProperties);
			if (!$field)
			{
				continue;
			}

			$value = $field->extractValue(
				['Field' => $fieldProperties['FieldName']],
				$currentValues,
				$errors
			);

			$prop = $field->getProperty();
			$prop['FieldName'] = $fieldProperties['FieldName'];
			$prop['Value'] = $value;
			$fields[$fieldProperties['FieldName']] = $prop;
		}

		return $fields;
	}

	private static function getStorageFields(int $storageId): array
	{
		$fieldCollection = (new StorageFieldProvider())->getByStorageId($storageId);

		$result = [];
		foreach ($fieldCollection as $field)
		{
			$result[] = $field->toProperty();
		}

		return $result;
	}

	private function getComplexDocumentId(): array
	{
		return $this->complexDocumentId;
	}

	private function setComplexDocumentId(array $complexDocumentId): void
	{
		$this->complexDocumentId = $complexDocumentId;
	}
}
