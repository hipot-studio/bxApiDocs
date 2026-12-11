<?php

namespace Bitrix\Crm\Recycling;

use Bitrix\Crm;
use Bitrix\Crm\Item;
use Bitrix\Crm\Service\PersonPhotoService;
use Bitrix\Crm\Model\Dynamic\MultifieldsSchema;
use Bitrix\Crm\Model\Dynamic\RecurringTable;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyRowConcealment;
use Bitrix\Crm\Multifield\OwnerEntityIdConverter;
use Bitrix\Main;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Recyclebin\Internals\Models\RecyclebinTable;

Main\Localization\Loc::loadMessages(__FILE__);

class DynamicController extends BaseController
{
	use ActivityControllerMixin;
	use ProductRowControllerMixin;
	use ObserverControllerMixin;
	use ChatControllerMixin;
	use WaitingControllerMixin;

	private const MULTIFIELD_FIELD_NAMES = [
		Item::FIELD_NAME_FM,
		Item::FIELD_NAME_HAS_PHONE,
		Item::FIELD_NAME_HAS_EMAIL,
		Item::FIELD_NAME_HAS_IMOL,
	];

	protected $entityTypeId;
	private bool $photoEraseMaintenance = false;

	/**
	 * Get an instance of the controller
	 *
	 * @param int $entityTypeId
	 * @return static
	 */
	public static function getInstance(int $entityTypeId): self
	{
		$instance = ServiceLocator::getInstance()->get('crm.recycling.dynamicController');
		$instance->setEntityTypeID($entityTypeId);

		return $instance;
	}

	/**
	 * @param int $entityTypeId
	 */
	public function setEntityTypeID(int $entityTypeId): void
	{
		$this->entityTypeId = $entityTypeId;
	}

	/**
	 * @return int
	 */
	public function getEntityTypeID(): int
	{
		return $this->entityTypeId;
	}

	/**
	 * @return int
	 */
	public function getSuspendedEntityTypeID(): int
	{
		if ($this->photoEraseMaintenance && \CCrmOwnerType::isPossibleDynamicTypeId($this->getEntityTypeID()))
		{
			return \CCrmOwnerType::getSuspendedDynamicTypeId($this->getEntityTypeID());
		}

		return \CCrmOwnerType::ResolveSuspended($this->getEntityTypeID());
	}

	/**
	 * @return string
	 */
	public function getRecyclebinEntityTypeName(): string
	{
		return Crm\Integration\Recyclebin\Dynamic::getEntityName($this->entityTypeId);
	}

	//region ProductRowController

	/**
	 * @inheritDoc
	 */
	public function getProductRowOwnerType(): string
	{
		return \CCrmOwnerTypeAbbr::ResolveByTypeID($this->getEntityTypeID());
	}

	/**
	 * @inheritDoc
	 */
	public function getProductRowSuspendedOwnerType(): string
	{
		return \CCrmOwnerTypeAbbr::ResolveByTypeID($this->getSuspendedEntityTypeID());
	}

	//endregion

	public function getActivityOwnerNotFoundMessage($entityTypeID, $entityID, array $params)
	{
		$entityTitle = Crm\Integration\Recyclebin\RecyclingManager::resolveEntityTitle(
			$entityTypeID,
			$entityID
		);

		return Main\Localization\Loc::getMessage(
			'CRM_DYNAMIC_CTRL_ACTIVITY_OWNER_NOT_FOUND',
			[
				'#OWNER_TITLE#' => $entityTitle,
				'#OWNER_ID#' => $entityID,
				'#ID#' => ($params['ID'] ?? ''),
				'#TITLE#' => ($params['title'] ?? '')
			]
		);
	}

	/**
	 * Returns array of field names that are allowed in entity data
	 *
	 * @return string[]
	 */
	public function getFieldNames(): array
	{
		return $this->getFactory()->getFieldsCollection()->getFieldNameList();
	}

	public function prepareEntityData($entityId, array $params = []): array
	{
		$fields = (isset($params['FIELDS']) && is_array($params['FIELDS']) ? $params['FIELDS'] : null);

		if(empty($fields))
		{
			throw new Main\ObjectNotFoundException("Could not find entity: #{$entityId}.");
		}

		$slots = ['FIELDS' => $this->filterEntityDataFields($fields)];

		$companyId = (int)($fields['COMPANY_ID'] ?? 0);
		if($companyId > 0)
		{
			$slots['COMPANY_ID'] = $companyId;
		}

		$item = $this->getFactory()->getItem($entityId);
		if (!$item)
		{
			throw new Main\ObjectNotFoundException("Could not find entity: #{$entityId}.");
		}

		$contacts = $item->getContactBindings();
		if(!empty($contacts))
		{
			foreach($contacts as $contact)
			{
				$slots['CONTACT_IDS'][] = (int)$contact['CONTACT_ID'];
			}
		}

		$slots = array_merge($slots, $this->prepareActivityData($entityId, $params));
		$slots = array_merge($slots, $this->prepareRecurringData($item, $params));

		return [
			// The name is kept in the recycle bin for everyone, so it is not the one of the reader.
			'TITLE' => LegacyRowConcealment::forNoReader(static fn () => $item->getHeading()),
			'SLOTS' => $slots,
		];
	}

	protected function prepareRecurringData(Crm\Item $item, array $params = []): array
	{
		if (!$this->getFactory()?->isRecurringSupported())
		{
			return [];
		}

		if (!$item->getIsRecurring())
		{
			return [];
		}

		$recurring = Crm\Service\Container::getInstance()
			->getRecurringBroker($item->getEntityTypeId())
			?->getById($item->getId())
		;

		if (!$recurring)
		{
			return [];
		}

		$data = $recurring->collectValues();
		$result = [];
		foreach ($data as $key => $value)
		{
			if ($value instanceof Main\Type\DateTime)
			{
				$value = $value->disableUserTime()->toString();
			}
			elseif ($value instanceof Main\Type\Date)
			{
				$value = $value->toString();
			}

			$result[$key] = $value;
		}

		return [
			'RECURRING' => $result,
		];
	}

	protected function filterEntityDataFields(array $fields): array
	{
		$allowedFieldNames = array_merge($this->getFieldNames(), [
			Item::FIELD_NAME_LAST_NAME,
			Item::FIELD_NAME_NAME,
			Item::FIELD_NAME_SECOND_NAME,
			Item::FIELD_NAME_HONORIFIC,
			Item::FIELD_NAME_BIRTHDATE,
			Item::FIELD_NAME_BIRTHDAY_SORT,
			'PHOTO',
		]);
		foreach ($allowedFieldNames as $key => $allowedFieldName)
		{
			if (
				str_starts_with($allowedFieldName, 'UF_') // remove user fields from own entity fields
				|| in_array($allowedFieldName, self::MULTIFIELD_FIELD_NAMES, true) // multifields stay in their table
			)
			{
				unset($allowedFieldNames[$key]);
			}
		}

		return array_filter(
			$fields,
			static function ($fieldName) use ($allowedFieldNames): bool {
				return in_array((string)$fieldName, $allowedFieldNames, true);
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * @param int $entityID
	 * @param array $params
	 */
	public function moveToBin($entityID, array $params = []): void
	{
		if (!\CCrmOwnerType::isPossibleDynamicTypeId($this->entityTypeId))
		{
			$this->moveToBinCore($entityID, $params);

			return;
		}
		$service = $this->photoService();
		$atomic = false;
		$result = PersonPhotoService::withMetadataScope(
			$this->entityTypeId,
			function () use ($entityID, $params, $service, &$atomic): Main\Result {
				$snapshot = $service->captureMetadataSnapshot($this->entityTypeId, (int)$entityID, true);
				if (!$snapshot->isSuccess())
				{
					return $snapshot;
				}
				$data = $snapshot->getData();
				$photoReference = $data['attachedObjectId'];
				$atomic = $photoReference > 0;
				$fields = $params['FIELDS'] ?? $this->getEntityFields((int)$entityID);
				if (!is_array($fields))
				{
					return (new Main\Result())->addError(new Main\Error('PHOTO_OWNER_CONFLICT', 'PHOTO_OWNER_CONFLICT'));
				}
				$fields['PHOTO'] = $photoReference;
				$fields['CATEGORY_ID'] = $data['categoryId'];
				$params['FIELDS'] = $fields;
				$this->moveToBinCore($entityID, $params, $photoReference > 0 ? $data : null);

				return new Main\Result();
			},
			static function () use (&$atomic): bool { return $atomic; },
		);
		if (!$result->isSuccess())
		{
			throw new Main\SystemException('PHOTO_STORAGE_FAILED');
		}
	}

	private function moveToBinCore($entityID, array $params, ?array $photoSnapshot = null): void
	{
		if(!Main\Loader::includeModule('recyclebin'))
		{
			throw new Main\InvalidOperationException("Could not load module RecycleBin.");
		}

		$fields = isset($params['FIELDS']) && is_array($params['FIELDS']) ? $params['FIELDS'] : null;
		if(empty($fields))
		{
			$fields = $params['FIELDS'] = $this->getEntityFields($entityID);
		}

		if(empty($fields))
		{
			throw new Main\ObjectNotFoundException("Could not find entity: #{$entityID}.");
		}

		$entityData = $this->prepareEntityData($entityID, $params);

		$recyclingEntity = Crm\Integration\Recyclebin\Dynamic::createRecycleBinEntity(
			$entityID,
			$this->entityTypeId
		);
		$recyclingEntity->setTitle($entityData['TITLE']);
		$recyclingEntity->setUserFieldEntityId(\CCrmOwnerType::ResolveUserFieldEntityID($this->entityTypeId));

		$slots = (
		isset($entityData['SLOTS']) && is_array($entityData['SLOTS'])
			? $entityData['SLOTS']
			: []
		);

		if ($photoSnapshot !== null)
		{
			$slots['PHOTO_LINK'] = $photoSnapshot;
			if ($photoSnapshot['diskFileId'] > 0)
			{
				$recyclingEntity->addFile($photoSnapshot['diskFileId'], Crm\Integration\StorageType::DiskName);
			}
		}

		$relations = DynamicRelationManager::getInstance($this->getEntityTypeID())
			->buildCollection($entityID, $slots);

		foreach($slots as $slotKey => $slotData)
		{
			$recyclingEntity->add($slotKey, $slotData);
		}

		$result = $recyclingEntity->save();
		$errors = $result->getErrors();
		if(!empty($errors))
		{
			throw new Main\SystemException($errors[0]->getMessage(), $errors[0]->getCode());
		}

		$recyclingEntityID = $recyclingEntity->getId();
		if ($photoSnapshot !== null && $photoSnapshot['diskFileId'] > 0)
		{
			$persisted = \Bitrix\Recyclebin\Recyclebin::getEntityData((int)$recyclingEntityID);
			$files = $persisted ? $persisted->getFiles() : [];
			$file = $files[$photoSnapshot['diskFileId']] ?? null;
			if (!is_array($file) || (int)($file['FILE_ID'] ?? 0) !== $photoSnapshot['diskFileId']
				|| ($file['STORAGE_TYPE'] ?? null) !== Crm\Integration\StorageType::DiskName)
			{
				throw new Main\SystemException('PHOTO_STORAGE_FAILED');
			}
		}
		if ($photoSnapshot !== null)
		{
			$photoSnapshot['binId'] = (int)$recyclingEntityID;
			$photoSnapshot['reason'] = 'item_delete';
			if (!$this->photoService()->enqueueCleanupSnapshot($photoSnapshot)->isSuccess())
			{
				throw new Main\SystemException('PHOTO_STORAGE_FAILED');
			}
		}

		$this->suspendMultifields($entityID, $recyclingEntityID);
		$this->suspendActivities($entityData, $entityID, $recyclingEntityID);
		$this->suspendDependenceElements($entityID, $recyclingEntityID);

		//region Relations
		foreach($relations as $relation)
		{
			/** @var Relation $relation */
			$relation->setRecycleBinID($this->getEntityTypeID(), $entityID, $recyclingEntityID);
			$relation->save();
		}

		DynamicRelationManager::getInstance($this->getEntityTypeID())
			->registerRecycleBin($recyclingEntityID, $entityID, $slots);
		//endregion
	}

	protected function getEntityFields(int $entityId): ?array
	{
		$item = $this->getFactory()->getItem($entityId);
		if ($item)
		{
			return $item->getCompatibleData();
		}

		return null;
	}

	protected function suspendDependenceElements(int $entityID, int $recyclingEntityID): void
	{
		$this->suspendTimeline($entityID, $recyclingEntityID);
		$this->suspendDocuments($entityID, $recyclingEntityID);
		$this->suspendLiveFeed($entityID, $recyclingEntityID);
		$this->suspendUtm($entityID, $recyclingEntityID);
		$this->suspendTracing($entityID, $recyclingEntityID);
		$this->suspendObservers($entityID, $recyclingEntityID);
		$this->suspendWaitings($entityID, $recyclingEntityID);
		$this->suspendChats($entityID, $recyclingEntityID);
		$this->suspendProductRows($entityID, $recyclingEntityID);
		$this->suspendCustomRelations($entityID, $recyclingEntityID);
		$this->suspendBadges($entityID, $recyclingEntityID);
		\Bitrix\Crm\Integration\AI\EventHandler::onItemMoveToBin(
			new Crm\ItemIdentifier($this->getEntityTypeID(), $entityID),
			new Crm\ItemIdentifier($this->getSuspendedEntityTypeID(), $recyclingEntityID),
		);
	}

	public function recover(int $entityID, array $params = []): ?int
	{
		if (!\CCrmOwnerType::isPossibleDynamicTypeId($this->entityTypeId))
		{
			return $this->recoverCore($entityID, $params);
		}
		$binId = (int)($params['ID'] ?? 0);
		if ($entityID <= 0 || $binId <= 0)
		{
			return null;
		}
		$preflight = self::loadPhotoBin($this->entityTypeId, $binId, false, false, true);
		if (!$preflight->isSuccess())
		{
			return null;
		}
		$result = PersonPhotoService::withMetadataScope(
			$this->entityTypeId,
			function () use ($entityID, $binId, $params): Main\Result {
				$bin = self::loadPhotoBin($this->entityTypeId, $binId, true, false, true);
				if (!$bin->isSuccess() || $bin->getData()['itemId'] !== $entityID)
				{
					return (new Main\Result())->addError(new Main\Error('PHOTO_OWNER_CONFLICT', 'PHOTO_OWNER_CONFLICT'));
				}
				$data = $bin->getData();
				if ($data['snapshot'] !== null)
				{
					$receipt = $this->photoService()->findPhotoRestoreReceipt($this->entityTypeId, $binId);
					if (!$receipt->isSuccess() || $receipt->getData()['itemId'] > 0)
					{
						return $receipt;
					}
				}
				$newId = $this->recoverCore($entityID, [
					'ID' => $binId, 'SLOTS' => $data['slots'], 'SLOT_MAP' => $data['slotMap'],
					'FILES' => $data['entity']->getFiles(), 'UF' => $params['UF'] ?? [],
					'DATETIME' => method_exists($data['entity'], 'getDateTime') ? $data['entity']->getDateTime() : null,
				], $data['snapshot'] !== null ? $binId : 0);
				if (!$newId)
				{
					return (new Main\Result())->addError(new Main\Error('PHOTO_STORAGE_FAILED', 'PHOTO_STORAGE_FAILED'));
				}

				return (new Main\Result())->setData(['itemId' => $newId]);
			},
		);

		return $result->isSuccess() ? ($result->getData()['itemId'] ?? null) : null;
	}

	/** Reads the exact persisted record through the core's compressed/legacy payload decoder. */
	public static function loadPhotoBin(
		int $typeId,
		int $binId,
		bool $lock = false,
		bool $allowMissing = false,
		bool $metadataOnly = false,
		?Main\DB\Connection $lockConnection = null,
	): Main\Result
	{
		$error = static fn(): Main\Result => (new Main\Result())->addError(
			new Main\Error('PHOTO_OWNER_CONFLICT', 'PHOTO_OWNER_CONFLICT'),
		);
		if ($binId <= 0 || !Loader::includeModule('recyclebin'))
		{
			return $error();
		}
		$query = RecyclebinTable::query()->setSelect(['ID', 'MODULE_ID', 'ENTITY_TYPE', 'ENTITY_ID'])->where('ID', $binId);
		$connection = $lockConnection ?? Main\Application::getConnection();
		$rows = $connection->query($query->getQuery(true) . ($lock ? ' FOR UPDATE' : ''));
		$rows->setReplacedAliases($query->getReplacedAliases());
		$row = $rows->fetch();
		if (!$row)
		{
			return $allowMissing ? (new Main\Result())->setData(['exists' => false]) : $error();
		}
		if ($row['MODULE_ID'] !== 'crm' || $row['ENTITY_TYPE'] !== Crm\Integration\Recyclebin\Dynamic::getEntityName($typeId)
			|| (int)$row['ENTITY_ID'] <= 0)
		{
			return $error();
		}
		$entity = \Bitrix\Recyclebin\Recyclebin::getEntityData($binId);
		if (!$entity instanceof \Bitrix\Recyclebin\Internals\Entity)
		{
			return $error();
		}
		return self::decodePhotoBinPayload(
			$typeId, $row, $entity->getData(), $metadataOnly, $entity,
		);
	}

	private static function decodePhotoBinPayload(
		int $typeId,
		array $row,
		iterable $payloadRows,
		bool $metadataOnly,
		?object $entity = null,
	): Main\Result
	{
		$error = static fn(): Main\Result => (new Main\Result())->addError(
			new Main\Error('PHOTO_OWNER_CONFLICT', 'PHOTO_OWNER_CONFLICT'),
		);
		$slots = [];
		$slotMap = [];
		$hasPhotoSnapshot = false;
		foreach ($payloadRows as $slot)
		{
			$key = (string)($slot['ACTION'] ?? '');
			if ($key === 'PHOTO_LINK')
			{
				if ($hasPhotoSnapshot)
				{
					return $error();
				}
				$hasPhotoSnapshot = true;
			}
			$value = $slot['DATA'] ?? null;
			if (is_string($value))
			{
				$value = unserialize($value, ['allowed_classes' => false]);
			}
			if ($key !== '' && is_array($value))
			{
				if (isset($slots[$key]))
				{
					return $error();
				}
				$slots[$key] = $value;
				$slotMap[$key] = (int)$slot['ID'];
			}
		}
		$fields = $slots['FIELDS'] ?? null;
		if (!is_array($fields))
		{
			return $error();
		}
		$snapshot = $slots['PHOTO_LINK'] ?? null;
		$photoReference = $fields['PHOTO'] ?? null;
		if (!in_array($photoReference, [null, 0, '0'], true))
		{
			if (is_string($photoReference) && preg_match('/^[1-9][0-9]*$/D', $photoReference) === 1
				&& (string)(int)$photoReference === $photoReference)
			{
				$photoReference = (int)$photoReference;
			}
			if (!is_int($photoReference) || $photoReference <= 0)
			{
				return $error();
			}
			if (!$metadataOnly)
			{
				$available = (new PersonPhotoService())->requireDiskAvailable($typeId);
				if (!$available->isSuccess())
				{
					return $available;
				}
			}

			$keys = ['version', 'typeId', 'itemId', 'categoryId', 'bFileId', 'diskFileId', 'attachedObjectId', 'storageId'];
			if (!is_array($snapshot) || array_keys($snapshot) !== $keys)
			{
				return $error();
			}
			foreach ($snapshot as $value)
			{
				if (!is_int($value) || $value < 0)
				{
					return $error();
				}
			}
			$files = $entity !== null ? $entity->getFiles() : [];
			$file = $files[$snapshot['diskFileId']] ?? null;
			if ($snapshot['attachedObjectId'] <= 0 || $snapshot['bFileId'] <= 0
				|| $snapshot['diskFileId'] <= 0 || $snapshot['storageId'] <= 0
				|| !is_array($file) || (int)($file['FILE_ID'] ?? 0) !== $snapshot['diskFileId']
				|| ($file['STORAGE_TYPE'] ?? null) !== Crm\Integration\StorageType::DiskName)
			{
				return $error();
			}
			$photoReference = $snapshot['attachedObjectId'];
			if ($snapshot['version'] !== 3 || $snapshot['typeId'] !== $typeId
				|| $snapshot['itemId'] !== (int)$row['ENTITY_ID'] || $photoReference !== (int)$fields['PHOTO']
				|| $snapshot['categoryId'] !== (int)($fields['CATEGORY_ID'] ?? 0))
			{
				return $error();
			}
		}
		elseif ($snapshot !== null || $hasPhotoSnapshot)
		{
			return $error();
		}

		return (new Main\Result())->setData([
			'exists' => true, 'itemId' => (int)$row['ENTITY_ID'], 'snapshot' => $snapshot,
			'slots' => $slots, 'slotMap' => $slotMap, 'entity' => $entity,
		]);
	}

	private function photoService(): PersonPhotoService
	{
		$locator = ServiceLocator::getInstance();

		return $locator->has(PersonPhotoService::class) ? $locator->get(PersonPhotoService::class) : new PersonPhotoService();
	}

	private function recoverCore(int $entityID, array $params, int $photoBinId = 0): ?int
	{
		if($entityID <= 0)
		{
			return null;
		}

		$recyclingEntityID = (int)($params['ID'] ?? 0);
		if($recyclingEntityID <= 0)
		{
			return null;
		}

		$slots = ($params['SLOTS'] ?? null);
		if(!is_array($slots))
		{
			return null;
		}

		$fields = ($slots['FIELDS'] ?? null);
		if(!(is_array($fields) && !empty($fields)))
		{
			return null;
		}

		$userFields = $this->restoreUserFieldsFromRecycleBin($params['UF'] ?? []);

		if(!empty($userFields))
		{
			$fields = array_merge($fields, $userFields);
		}

		unset(
			$fields['ID'], $fields['COMPANY_ID'], $fields['CONTACT_ID'],
			$fields['CONTACT_IDS'], $fields['PRODUCT_ROWS'], $fields['PHOTO'],
		);
		foreach (self::MULTIFIELD_FIELD_NAMES as $fieldName)
		{
			unset($fields[$fieldName]);
		}

		$relationMap = RelationMap::createByEntity($this->getEntityTypeID(), $entityID, $recyclingEntityID);
		$relationMap->build();

		DynamicRelationManager::getInstance($this->getEntityTypeID())
			->prepareRecoveryFields($fields, $relationMap);

		$item = $this->createItem($fields);

		$operation = $this->getFactory()->getRestoreOperation($item);
		$operation
			->disableAllChecks()
		;

		$result = $photoBinId > 0
			? ($operation instanceof \Bitrix\Crm\Service\Operation\Dynamic\PhotoOperationInterface
				? $operation->launchWithPhotoRestoreFromBin($photoBinId)
				: (new Main\Result())->addError(new Main\Error('PHOTO_OWNER_CONFLICT', 'PHOTO_OWNER_CONFLICT')))
			: $operation->launch();
		if (!$result->isSuccess())
		{
			return null;
		}

		$newEntityID = $item->getId();
		if($newEntityID <= 0)
		{
			return null;
		}

		$this->recoverMultifields($recyclingEntityID, $newEntityID);

		//region Relation
		Relation::updateEntityID($this->getEntityTypeID(), $entityID, $newEntityID, $recyclingEntityID);
		//endregion

		$this->recoverDependenceElements($recyclingEntityID, $newEntityID);

		$requisiteLinks = isset($slots['REQUISITE_LINKS']) ? $slots['REQUISITE_LINKS'] : null;
		if(is_array($requisiteLinks) && !empty($requisiteLinks))
		{
			for($i = 0, $length = count($requisiteLinks); $i < $length; $i++)
			{
				$requisiteLinks[$i]['ENTITY_TYPE_ID'] = $this->getEntityTypeID();
				$requisiteLinks[$i]['ENTITY_ID'] = $newEntityID;
			}
			Crm\EntityRequisite::setLinks($requisiteLinks);
		}
		$this->recoverActivities($recyclingEntityID, $entityID, $newEntityID, $params, $relationMap);
		$this->recoverRecurring($recyclingEntityID, $entityID, $newEntityID, $params, $relationMap);

		//region Relation
		Relation::unregisterRecycleBin($recyclingEntityID);
		Relation::deleteJunks();
		//endregion

		return $newEntityID;
	}

	private function recoverRecurring(
		int $recyclingEntityId,
		int $entityId,
		int $newEntityId,
		array $params,
		RelationMap $relationMap,
	): void
	{
		$recurringData = $params['SLOTS']['RECURRING'] ?? null;
		if (empty($recurringData) || !is_array($recurringData))
		{
			return;
		}

		$recurringData['ITEM_ID'] = $newEntityId;
		unset($recurringData['UPDATED_AT']);

		if (!empty($recurringData['LAST_EXECUTION']))
		{
			$recurringData['LAST_EXECUTION'] = new Main\Type\Date($recurringData['LAST_EXECUTION']);
		}

		if (!empty($recurringData['NEXT_EXECUTION']))
		{
			$recurringData['NEXT_EXECUTION'] = new Main\Type\Date($recurringData['NEXT_EXECUTION']);
		}

		if (!empty($recurringData['START_DATE']))
		{
			$recurringData['START_DATE'] = new Main\Type\Date($recurringData['START_DATE']);
		}

		if (!empty($recurringData['CREATED_AT']))
		{
			$recurringData['CREATED_AT'] = new Main\Type\DateTime($recurringData['CREATED_AT']);
		}

		RecurringTable::add($recurringData);
	}

	protected function recoverDependenceElements(int $recyclingEntityID, int $newEntityID): void
	{
		$this->recoverTimeline($recyclingEntityID, $newEntityID);
		$this->recoverDocuments($recyclingEntityID, $newEntityID);
		$this->recoverLiveFeed($recyclingEntityID, $newEntityID);
		$this->recoverUtm($recyclingEntityID, $newEntityID);
		$this->recoverTracing($recyclingEntityID, $newEntityID);
		$this->recoverObservers($recyclingEntityID, $newEntityID);
		$this->recoverWaitings($recyclingEntityID, $newEntityID);
		$this->recoverChats($recyclingEntityID, $newEntityID);
		$this->recoverProductRows($recyclingEntityID, $newEntityID);
		$this->recoverCustomRelations($recyclingEntityID, $newEntityID);
		$this->recoverBadges($recyclingEntityID, $newEntityID);
		\Bitrix\Crm\Integration\AI\EventHandler::onItemRestoreFromRecycleBin(
			new Crm\ItemIdentifier($this->getEntityTypeID(), $newEntityID),
			new Crm\ItemIdentifier($this->getSuspendedEntityTypeID(), $recyclingEntityID),
		);
	}

	protected function createItem(array $fields): Crm\Item
	{
		$factory = $this->getFactory();

		$item = $factory->createItem();
		// remove parent field values, because actual values will be restored in recoverCustomRelations
		foreach ($fields as $name => $value)
		{
			if (Crm\Service\ParentFieldManager::isParentFieldName($name))
			{
				unset($fields[$name]);
			}
			$field = $factory->getFieldsCollection()->getField($name);
			if (
				$field
				&& $field->getType() === Crm\Field::TYPE_DATETIME
				&& !$field->isValueEmpty($value)
			)
			{
				if ($field->isUserField())
				{
					if (is_array($value))
					{
						$values = [];
						foreach ($value as $singleValue)
						{
							$values[] = is_string($singleValue)
								? new Main\Type\DateTime($singleValue)
								: $singleValue;
						}
						$fields[$name] = $values;
					}
					elseif (is_string($value))
					{
						$fields[$name] = new Main\Type\DateTime($value);
					}
				}
				elseif (is_array($value))
				{
					$values = [];
					foreach ($value as $singleValue)
					{
						$values[] = Main\Type\DateTime::createFromUserTime($singleValue);
					}
					$fields[$name] = $values;
				}
				else
				{
					$fields[$name] = Main\Type\DateTime::createFromUserTime($value);
				}
			}
		}
		$item->setFromCompatibleData($fields);

		if($item)
		{
			$categoryId = $item->getCategoryId();

			if(!$factory->getCategory((int)$categoryId))
			{
				$item->setCategoryId($factory->getDefaultCategory()->getId());
			}

			if($factory->isStagesEnabled() && !$factory->getStage((string)$item->getStageId()))
			{
				$stages = $factory->getStages($item->getCategoryId())->getAll();
				$item->setStageId($stages[0]->getStatusId());
			}

			return $item;
		}

		throw new Main\ArgumentException('Could not create factory', 'entityTypeId');
	}

	/** The caller holds the exclusive type lock before enumerating persisted bin references. */
	public function getPhotoReferenceSnapshots(int $limit, int $afterBinId = 0): Main\Result
	{
		if ($limit <= 0 || $afterBinId < 0 || !\CCrmOwnerType::isPossibleDynamicTypeId($this->entityTypeId))
		{
			return (new Main\Result())->addError(new Main\Error('PHOTO_OWNER_CONFLICT', 'PHOTO_OWNER_CONFLICT'));
		}
		$connection = Main\Application::getConnection();
		if (!Loader::includeModule('recyclebin'))
		{
			try
			{
				if ($connection->isTableExists('b_recyclebin'))
				{
					$helper = $connection->getSqlHelper();
					$row = $connection->query(
						'SELECT ' . $helper->quote('ID') . ' FROM ' . $helper->quote('b_recyclebin')
						. ' WHERE ' . $helper->quote('MODULE_ID') . ' = ' . $helper->convertToDbString('crm')
						. ' AND ' . $helper->quote('ENTITY_TYPE') . ' = '
						. $helper->convertToDbString('crm_dynamic_' . $this->entityTypeId)
						. ' LIMIT 1 FOR UPDATE',
					)->fetch();
					if ($row)
					{
						return (new Main\Result())->addError(
							new Main\Error('PHOTO_OWNER_CONFLICT', 'PHOTO_OWNER_CONFLICT'),
						);
					}
				}
			}
			catch (\Throwable)
			{
				return (new Main\Result())->addError(new Main\Error('PHOTO_OWNER_CONFLICT', 'PHOTO_OWNER_CONFLICT'));
			}

			return (new Main\Result())->setData([
				'snapshots' => [],
				'nextBinId' => $afterBinId,
				'complete' => true,
			]);
		}
		$limit = min($limit, 1000);
		$query = RecyclebinTable::query()->setSelect(['ID'])->where('MODULE_ID', 'crm')
			->where('ENTITY_TYPE', Crm\Integration\Recyclebin\Dynamic::getEntityName($this->entityTypeId))
			->where('ID', '>', $afterBinId)->setOrder(['ID' => 'ASC'])->setLimit($limit + 1)
		;
		$rows = $connection->query($query->getQuery(true) . ' FOR UPDATE');
		$rows->setReplacedAliases($query->getReplacedAliases());
		$ids = array_map('intval', array_column($rows->fetchAll(), 'ID'));
		$complete = count($ids) <= $limit;
		if (!$complete)
		{
			array_pop($ids);
		}
		$snapshots = [];
		foreach ($ids as $id)
		{
			$bin = self::loadPhotoBin($this->entityTypeId, $id, true, false, true);
			if (!$bin->isSuccess())
			{
				return $bin;
			}
			$snapshot = $bin->getData()['snapshot'];
			if ($snapshot !== null)
			{
				$snapshot['binId'] = $id;
				$snapshots[] = $snapshot;
			}
		}

		return (new Main\Result())->setData(['snapshots' => $snapshots,
			'nextBinId' => $ids === [] ? $afterBinId : max($ids), 'complete' => $complete]);
	}

	public function erase($entityID, array $params = []): void
	{
		if (!\CCrmOwnerType::isPossibleDynamicTypeId($this->entityTypeId))
		{
			$this->eraseCore($entityID, $params);

			return;
		}
		$binId = (int)($params['ID'] ?? 0);
		$result = PersonPhotoService::withBinMetadataScope(
			$this->entityTypeId,
			$binId,
			function (array $data) use ($entityID, $params, $binId): Main\Result {
				$fields = $params['SLOTS']['FIELDS'] ?? null;
				$current = $data['slots']['FIELDS'];
				if ($data['itemId'] !== (int)$entityID || !is_array($fields)
					|| (int)($fields['PHOTO'] ?? 0) !== (int)($current['PHOTO'] ?? 0)
					|| (int)($fields['CATEGORY_ID'] ?? 0) !== (int)($current['CATEGORY_ID'] ?? 0)
					|| ($params['SLOTS']['PHOTO_LINK'] ?? null) !== $data['snapshot'])
				{
					return (new Main\Result())->addError(new Main\Error('PHOTO_OWNER_CONFLICT', 'PHOTO_OWNER_CONFLICT'));
				}
				if ($data['snapshot'] !== null)
				{
					$snapshot = $data['snapshot'];
					$snapshot['binId'] = $binId;
					$snapshot['reason'] = 'bin_erase';
					$intent = $this->photoService()->enqueueCleanupSnapshot($snapshot);
					if (!$intent->isSuccess())
					{
						return $intent;
					}
				}
				$previous = $this->photoEraseMaintenance;
				$this->photoEraseMaintenance = true;
				try
				{
					$this->eraseCore($entityID, ['ID' => $binId, 'SLOTS' => $data['slots'],
						'SLOT_MAP' => $data['slotMap'], 'FILES' => $data['entity']->getFiles()]);
				}
				finally
				{
					$this->photoEraseMaintenance = $previous;
				}

				return new Main\Result();
			},
		);
		if (!$result->isSuccess())
		{
			throw new Main\SystemException('PHOTO_STORAGE_FAILED');
		}
	}

	private function eraseCore($entityID, array $params): void
	{
		if($entityID <= 0)
		{
			throw new Main\ArgumentException('Must be greater than zero.', 'entityID');
		}

		$recyclingEntityID = (int)($params['ID'] ?? 0);
		if($recyclingEntityID <= 0)
		{
			throw new Main\ArgumentException('Could not find parameter named: "ID".', 'params');
		}

		$relationMap = RelationMap::createByEntity($this->getEntityTypeID(), $entityID, $recyclingEntityID);
		$relationMap->build();

		$this->eraseActivities($recyclingEntityID, $params, $relationMap);
		$this->eraseDependenceElements($recyclingEntityID);
		$this->eraseSuspendedMultifields($recyclingEntityID);

		Relation::deleteByRecycleBin($recyclingEntityID);
	}

	protected function eraseDependenceElements(int $recyclingEntityID): void
	{
		$this->eraseSuspendProductRows($recyclingEntityID);
		$this->eraseSuspendedTimeline($recyclingEntityID);
		$this->eraseSuspendedDocuments($recyclingEntityID);
		$this->eraseSuspendedLiveFeed($recyclingEntityID);
		$this->eraseSuspendedUtm($recyclingEntityID);
		$this->eraseSuspendedTracing($recyclingEntityID);
		$this->eraseSuspendedObservers($recyclingEntityID);
		$this->eraseSuspendedWaitings($recyclingEntityID);
		$this->eraseSuspendedChats($recyclingEntityID);
		$this->eraseSuspendedCustomRelations($recyclingEntityID);
		$this->eraseSuspendedBadges($recyclingEntityID);
		\Bitrix\Crm\Integration\AI\EventHandler::onItemDelete(
			new Crm\ItemIdentifier($this->getSuspendedEntityTypeID(), $recyclingEntityID),
		);
	}

	protected function eraseSuspendedObservers($recyclingEntityID): void
	{
		if ($this->photoEraseMaintenance)
		{
			Crm\Observer\Entity\ObserverTable::deleteByFilter([
				'ENTITY_TYPE_ID' => $this->getSuspendedEntityTypeID(),
				'ENTITY_ID' => $recyclingEntityID,
			]);

			return;
		}
		Crm\Observer\ObserverManager::deleteByOwner($this->getSuspendedEntityTypeID(), $recyclingEntityID);
	}

	// Multifields of a smart process stay in b_crm_field_multi and move between the owners, whatever the capability.
	// Not MultiFieldControllerMixin: the delete takes the item off the duplicate index, the recover registers it back.
	private function suspendMultifields(int $entityID, int $recyclingEntityID): void
	{
		if (!$this->hasOwnMultifields())
		{
			return;
		}

		\CCrmFieldMulti::Rebind(
			OwnerEntityIdConverter::toEntityId($this->getEntityTypeID()),
			$entityID,
			OwnerEntityIdConverter::toEntityId($this->getSuspendedEntityTypeID()),
			$recyclingEntityID
		);
	}

	private function recoverMultifields(int $recyclingEntityID, int $newEntityID): void
	{
		if (!$this->hasOwnMultifields())
		{
			return;
		}

		\CCrmFieldMulti::Rebind(
			OwnerEntityIdConverter::toEntityId($this->getSuspendedEntityTypeID()),
			$recyclingEntityID,
			OwnerEntityIdConverter::toEntityId($this->getEntityTypeID()),
			$newEntityID
		);

		if (MultifieldsSchema::getInstance()->isReady($this->getEntityTypeID()))
		{
			$this->writeHasMultifields($newEntityID);
		}

		if ($this->getFactory()->isMultiFieldsEnabled())
		{
			$this->registerMultifieldsDuplicateCriteria($newEntityID);
		}
	}

	// The restore operation saw no values: they are read past the cache, warmed empty for the new ID before the rebind.
	private function registerMultifieldsDuplicateCriteria(int $entityID): void
	{
		$values = Crm\Service\Container::getInstance()
			->getMultifieldStorage()
			->getFresh(new Crm\ItemIdentifier($this->getEntityTypeID(), $entityID))
		;

		Crm\Integrity\DuplicateManager::getCriterionRegistrar($this->getEntityTypeID(), false)->register(
			(new Crm\Integrity\CriterionRegistrar\Data())
				->setEntityTypeId($this->getEntityTypeID())
				->setEntityId($entityID)
				->setCurrentFields([Item::FIELD_NAME_FM => Crm\Multifield\Assembler::arrayByCollection($values)])
		);
		$personResult = Crm\Integrity\DynamicPersonIndexSynchronizer::synchronizeItem($this->getEntityTypeID(), $entityID);
		if (!$personResult->isSuccess())
		{
			throw new Main\InvalidOperationException(implode('; ', $personResult->getErrorMessages()));
		}
	}

	// The restore operation saw no values, and without the capability it does not calculate HAS_* at all.
	// The cache of the new ID may have been warmed empty before the rebind.
	private function writeHasMultifields(int $entityID): void
	{
		$values = Crm\Service\Container::getInstance()
			->getMultifieldStorage()
			->getFresh(new Crm\ItemIdentifier($this->getEntityTypeID(), $entityID))
			->toArray()
		;

		$hasFields = [
			Item::FIELD_NAME_HAS_PHONE => \CCrmFieldMulti::HasValues($values, \CCrmFieldMulti::PHONE),
			Item::FIELD_NAME_HAS_EMAIL => \CCrmFieldMulti::HasValues($values, \CCrmFieldMulti::EMAIL),
			Item::FIELD_NAME_HAS_IMOL => \CCrmFieldMulti::HasImolValues($values),
		];

		$connection = Main\Application::getConnection();
		$helper = $connection->getSqlHelper();
		$set = [];
		foreach ($hasFields as $fieldName => $hasValues)
		{
			$set[] = $helper->quote($fieldName) . " = '" . ($hasValues ? 'Y' : 'N') . "'";
		}

		$connection->queryExecute(
			'UPDATE ' . $helper->quote($this->getFactory()->getDataClass()::getTableName())
			. ' SET ' . implode(', ', $set)
			. ' WHERE ID = ' . $entityID
		);
	}

	private function eraseSuspendedMultifields(int $recyclingEntityID): void
	{
		if (!$this->hasOwnMultifields())
		{
			return;
		}

		(new \CCrmFieldMulti())->DeleteByElement(
			OwnerEntityIdConverter::toEntityId($this->getSuspendedEntityTypeID()),
			$recyclingEntityID
		);
	}

	private function hasOwnMultifields(): bool
	{
		return \CCrmOwnerType::isPossibleDynamicTypeId($this->getEntityTypeID());
	}

	public function eraseAll(): void
	{
		if (Loader::includeModule('recyclebin'))
		{
			$entityType = Crm\Integration\Recyclebin\Dynamic::getEntityName($this->getEntityTypeID());
			Crm\Agent\Recyclebin\EraseStepper::bind(0, [$entityType]);
		}
	}

	public function countItemsInRecycleBin(): int
	{
		if (Loader::includeModule('recyclebin'))
		{
			return RecyclebinTable::getCount([
				'=MODULE_ID' => 'crm',
				'=ENTITY_TYPE' => $this->getRecyclebinEntityTypeName(),
			]);
		}

		return 0;
	}

	private function getFactory(): Crm\Service\Factory
	{
		$factory = \Bitrix\Crm\Service\Container::getInstance()->getFactory($this->getEntityTypeID());
		if (!$factory)
		{
			throw new Main\ObjectNotFoundException('No factory found');
		}

		return $factory;
	}
}
