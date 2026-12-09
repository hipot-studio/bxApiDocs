<?php

namespace Bitrix\Recyclebin\Internals;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Recyclebin\Internals\Models\RecyclebinDataTable;
use Bitrix\Recyclebin\Internals\Models\RecyclebinFileTable;
use Bitrix\Recyclebin\Internals\Models\RecyclebinTable;
use Bitrix\Main\UserField\Internal\UserFieldHelper;
use Bitrix\Main\Application;
use Bitrix\Recyclebin\Internals\Models\RecyclebinUfTable;
use Bitrix\Recyclebin\Internals\UserFieldManager\BaseField;
use Bitrix\Recyclebin\Internals\UserFieldManager\DiskRichTextField;
use Bitrix\Recyclebin\Internals\UserFieldManager\Factory;
use Bitrix\Recyclebin\Internals\UserFieldManager\RichTextField;
use Bitrix\Recyclebin\Internals\UserFieldManager\RichTextRestorePlan;

class Entity
{
	/** A save that has failed is rolled back, so it has no record to tell: the id is null. */
	private const FAILED_SAVE_DATA = ['ID' => null];

	private $id;
	private $siteId;
	private $entityId;
	private $entityType;
	private $moduleId;
	private $ownerId;
	private $title;
	private ?DateTime $dateTime = null;
	private $data = [];
	private $files = [];
	private ?string $userFieldEntityId = null;
	private ?array $userFieldsValues = null;
	private array $richTextRestorePlans = [];
	private array $diskErasePlans = [];

	public function __construct($entityId, $entityType, $moduleId)
	{
		$this->setEntityType($entityType);
		$this->setEntityId($entityId);
		$this->setModuleId($moduleId);
	}

	/**
	 * @return Result
	 */
	public function save()
	{
		$result = new Result();
		$resultData = [];
		$cleanupPlans = [];
		$connection = Application::getConnection();
		$this->setId(null);

		$data = [
			'NAME' => $this->getTitle(),
			'SITE_ID' => $this->getSiteId(),
			'ENTITY_ID' => $this->getEntityId(),
			'ENTITY_TYPE' => $this->getEntityType(),
			'MODULE_ID' => $this->getModuleId(),
			'USER_ID' => $this->getOwnerId(),
		];

		$connection->startTransaction();
		try
		{
			$recyclebin = RecyclebinTable::add($data);
			$resultData = ['ID'=>$recyclebin->getId()];

			if (!$recyclebin->isSuccess())
			{
				$result->addErrors($recyclebin->getErrors());
				$this->rollbackSave($connection, $cleanupPlans);

				return $result->setData(self::FAILED_SAVE_DATA);
			}

			$this->setId($recyclebin->getId());

			foreach ($this->getData() as $action => $data)
			{
				$dataResult = DataStorage::add((int)$this->getId(), (string)$action, serialize($data));
				if (!$dataResult->isSuccess())
				{
					$result->addErrors($dataResult->getErrors());
					$this->rollbackSave($connection, $cleanupPlans);

					return $result->setData(self::FAILED_SAVE_DATA);
				}

				if(!isset($resultData['DATA']))
				{
					$resultData['DATA'] = [];
				}
				$resultData['DATA'][$action] = $dataResult->getId();
			}

			foreach ($this->getFiles() as $fileId => $storageType)
			{
				RecyclebinFileTable::add(
					[
						'RECYCLEBIN_ID' => $this->getId(),
						'FILE_ID'       => $fileId,
						'STORAGE_TYPE'  => $storageType['STORAGE_TYPE'],
					],
				);
			}

			$userFieldsResult = $this->getUserFieldsValuesToSave();
			$userFieldsData = $userFieldsResult->getData();
			$cleanupPlans = $userFieldsData['cleanupPlans'] ?? [];
			if (!$userFieldsResult->isSuccess())
			{
				$result->addErrors($userFieldsResult->getErrors());
				$this->rollbackSave($connection, $cleanupPlans);

				return $result->setData(self::FAILED_SAVE_DATA);
			}

			$userFields = $userFieldsData['values'] ?? null;
			if (!empty($userFields))
			{
				$ufResult = $this->addUserFieldsRow([
					'RECYCLEBIN_ID' => $this->getId(),
					'UF_ENTITY_ID' => $this->getUserFieldEntityId(),
					'DATA' => $userFields,
				]);
				if (!$ufResult->isSuccess())
				{
					$result->addErrors($ufResult->getErrors());
					$this->rollbackSave($connection, $cleanupPlans);

					return $result->setData(self::FAILED_SAVE_DATA);
				}
				$resultData['UF'] = $ufResult->getId();
			}

			$connection->commitTransaction();
			$result->setData($resultData);
		}
		catch (\Throwable $e)
		{
			$this->rollbackSave($connection, $cleanupPlans);
			$result
				->setData(self::FAILED_SAVE_DATA)
				->addError(new Error($e->getMessage(), (string)$e->getCode()))
			;
		}

		return $result;
	}

	public function commitUserFieldsRestore(): Result
	{
		return $this->finalizeUserFieldsRestore('commitRestore');
	}

	public function rollbackUserFieldsRestore(): Result
	{
		return $this->finalizeUserFieldsRestore('rollbackRestore');
	}

	public function hasOnlyDiskUserFieldsRestorePlans(): bool
	{
		$hasRestorableField = false;
		foreach ($this->richTextRestorePlans as $restore)
		{
			if (!$restore['manager'] instanceof DiskRichTextField)
			{
				return false;
			}
			$hasRestorableField = $hasRestorableField
				|| $restore['plan']->action === RichTextRestorePlan::ACTION_RESTORE;
		}

		return $hasRestorableField;
	}

	/**
	 * @return string
	 */
	public function getTitle()
	{
		return $this->title;
	}

	/**
	 * @param string $title
	 */
	public function setTitle($title)
	{
		$this->title = $title;
	}

	/**
	 * @return mixed
	 */
	public function getSiteId()
	{
		if (!$this->siteId)
		{
			$this->setSiteId(SITE_ID);
		}

		return $this->siteId;
	}

	/**
	 * @param mixed $siteId
	 */
	public function setSiteId($siteId)
	{
		$this->siteId = $siteId;
	}

	/**
	 * @return string|int
	 */
	public function getEntityId()
	{
		return $this->entityId;
	}

	/**
	 * @param string|int $entityId
	 */
	public function setEntityId($entityId)
	{
		$this->entityId = $entityId;
	}

	/**
	 * @return string
	 */
	public function getEntityType()
	{
		return $this->entityType;
	}

	/**
	 * @param string $entityType
	 */
	public function setEntityType($entityType)
	{
		$this->entityType = $entityType;
	}

	/**
	 * @return string
	 */
	public function getModuleId()
	{
		return $this->moduleId;
	}

	/**
	 * @param string $moduleId
	 */
	public function setModuleId($moduleId)
	{
		$this->moduleId = $moduleId;
	}

	/**
	 * @return int
	 */
	public function getOwnerId()
	{
		if (!$this->ownerId)
		{
			$this->setOwnerId(User::getCurrentUserId());
		}

		return $this->ownerId;
	}

	/**
	 * @param int $ownerId
	 */
	public function setOwnerId($ownerId)
	{
		$this->ownerId = $ownerId;
	}

	public function setDateTime(?DateTime $dateTime): void
	{
		$this->dateTime = $dateTime;
	}

	public function getDateTime(): ?DateTime
	{
		return $this->dateTime;
	}

	/**
	 * @return array
	 */
	public function getData()
	{
		return $this->data;
	}

	public function setData(array $data)
	{
		$this->data = $data;
	}

	/**
	 * @return mixed
	 */
	public function getId()
	{
		return $this->id;
	}

	/**
	 * @param mixed $id
	 */
	public function setId($id)
	{
		$this->id = $id;
	}

	/**
	 * @return array
	 */
	public function getFiles()
	{
		return $this->files;
	}

	/**
	 * @param array $files
	 */
	public function setFiles(array $files)
	{
		$this->files = $files;
	}

	public function getUserFieldEntityId(): ?string
	{
		return $this->userFieldEntityId;
	}

	public function setUserFieldEntityId($userFieldEntityId): void
	{
		$this->userFieldEntityId = $userFieldEntityId;
	}

	/**
	 * @param string $action Name of current action/name/index of data
	 * @param array $data
	 */
	public function add($action, array $data)
	{
		$this->data[$action] = $data;
	}

	/**
	 * @param $fileId
	 * @param string $storageType
	 */
	public function addFile($fileId, $storageType = '')
	{
		$this->files[$fileId] = [
			'FILE_ID'      => $fileId,
			'STORAGE_TYPE' => $storageType
		];
	}

	public function setUserFieldsValues(?array $values): void
	{
		$this->userFieldsValues = $values;
	}

	public function getUserFieldsValues(): ?array
	{
		return $this->userFieldsValues;
	}

	public function onMoveFromRecyclebin(): Result
	{
		$result = new Result();
		$restorePlans = [];
		$this->richTextRestorePlans = [];
		$userFields = $this->getUserFieldsValues();
		if (is_array($userFields))
		{
			foreach ($userFields as $fieldName => $field)
			{
				$field['FIELD_NAME'] = $fieldName;
				$field['ENTITY_ID'] = $this->getUserFieldEntityId();
				$field['VALUE'] ??= null;
				$manager = $this->getUserFieldManager($field);
				if ($manager instanceof RichTextField && array_key_exists(RichTextField::SNAPSHOT_KEY, $field))
				{
					$snapshot = $field[RichTextField::SNAPSHOT_KEY];
					$fieldId = (int)($snapshot['field']['id'] ?? 0);
					$prepared = $manager->prepareRestore($snapshot, $this->loadUserFieldById($fieldId));
					$plan = $prepared->getData()['plan'] ?? null;
					if (!$prepared->isSuccess() || !$plan instanceof RichTextRestorePlan)
					{
						if ($prepared->isSuccess())
						{
							$prepared->addError(new Error('Rich text restore plan is invalid.', 'RECYCLEBIN_RTF_SNAPSHOT_INVALID'));
						}
						foreach ($restorePlans as $restore)
						{
							$restore['manager']->rollbackRestore($restore['plan']);
						}

						return $result->addErrors($prepared->getErrors());
					}
					$restorePlans[] = ['manager' => $manager, 'plan' => $plan];
					$restoredField = $manager->applyPreparedValue($plan, $userFields[$fieldName]);
					if ($restoredField === null)
					{
						unset($userFields[$fieldName]);
					}
					else
					{
						$userFields[$fieldName] = $restoredField;
					}

					continue;
				}

				$manager->onRestoreFromRecycleBin($field['VALUE']);
				$userFields[$fieldName]['VALUE'] = $field['VALUE'];
			}
			$this->setUserFieldsValues($userFields);
		}
		$this->richTextRestorePlans = $restorePlans;

		return $result;
	}

	public function onRemoveFromRecyclebin(): Result
	{
		$result = new Result();
		$this->diskErasePlans = [];
		$userFields = $this->getUserFieldsValues();
		if (is_array($userFields))
		{
			foreach ($userFields as $fieldName => $field)
			{
				$field['FIELD_NAME'] = $fieldName;
				$field['ENTITY_ID'] = $this->getUserFieldEntityId();
				$field['VALUE'] ??= null;
				$manager = $this->getUserFieldManager($field);
				if ($manager instanceof RichTextField && array_key_exists(RichTextField::SNAPSHOT_KEY, $field))
				{
					if ($manager instanceof DiskRichTextField)
					{
						$this->diskErasePlans[] = [
							'manager' => $manager,
							'snapshot' => $field[RichTextField::SNAPSHOT_KEY],
						];

						continue;
					}
					$erased = $manager->eraseSnapshot($field[RichTextField::SNAPSHOT_KEY]);
					if (!$erased->isSuccess())
					{
						return $result->addErrors($erased->getErrors());
					}

					continue;
				}

				$manager->onEraseFromRecycleBin($field['VALUE']);
			}
		}

		return $result;
	}

	public function commitDiskUserFieldsErase(): Result
	{
		$result = new Result();
		foreach ($this->diskErasePlans as $plan)
		{
			$erased = $plan['manager']->eraseSnapshot($plan['snapshot']);
			if (!$erased->isSuccess())
			{
				return $result->addErrors($erased->getErrors());
			}
		}
		$this->diskErasePlans = [];

		return $result;
	}

	protected function getUserFieldsValuesToSave(): Result
	{
		$result = new Result();
		$ufEntityId = $this->getUserFieldEntityId();
		if ($ufEntityId === null)
		{
			return $result->setData(['values' => null, 'cleanupPlans' => []]);
		}

		$recyclebinUserFields = [];
		$cleanupPlans = [];
		foreach ($this->loadUserFieldsToSave() as $field)
		{
			$field['VALUE'] ??= null;
			if ($field['VALUE'] === false)
			{
				// GetUserFields() leaves false on every field of an entity without a row of values
				$field['VALUE'] = null;
			}
			$manager = $this->getUserFieldManager($field);
			if ($manager instanceof RichTextField)
			{
				if ($field['VALUE'] === null || $field['VALUE'] === '' || $field['VALUE'] === [])
				{
					continue;
				}

				$prepared = $manager->prepareSnapshot(
					$field['VALUE'],
					'recyclebin-' . $this->getId() . '-' . (int)$field['ID'],
				);
				$preparedData = $prepared->getData();
				$cleanupValues = $preparedData['cleanupValues'] ?? [];
				if ($cleanupValues !== [])
				{
					$cleanupPlans[] = ['manager' => $manager, 'values' => $cleanupValues];
				}
				if (!$prepared->isSuccess())
				{
					return $result
						->setData(['values' => null, 'cleanupPlans' => $cleanupPlans])
						->addErrors($prepared->getErrors())
					;
				}

				$recyclebinUserFields[$field['FIELD_NAME']] = [
					'USER_TYPE_ID' => $field['USER_TYPE_ID'],
					'MULTIPLE' => $field['MULTIPLE'],
					'VALUE' => $preparedData['VALUE'],
					RichTextField::SNAPSHOT_KEY => $preparedData[RichTextField::SNAPSHOT_KEY],
				];

				continue;
			}

			$manager->onMoveToRecycleBin($field['VALUE']);
			if (
				$field['VALUE'] === null
				|| $field['VALUE'] === ''
				|| $field['VALUE'] === []
			)
			{
				continue;
			}

			$recyclebinUserFields[$field['FIELD_NAME']] = [
				'USER_TYPE_ID' => $field['USER_TYPE_ID'],
				'MULTIPLE' => $field['MULTIPLE'],
				'VALUE' => $field['VALUE'],
			];
		}

		return $result->setData([
			'values' => $recyclebinUserFields,
			'cleanupPlans' => $cleanupPlans,
		]);
	}

	protected function loadUserFieldsToSave(): array
	{
		$fieldTypeManager = UserFieldHelper::getInstance()->getManager();
		$languageId = Application::getInstance()->getContext()->getLanguage();

		return $fieldTypeManager?->GetUserFields(
			$this->getUserFieldEntityId(),
			$this->getEntityId(),
			$languageId,
		) ?? [];
	}

	protected function getUserFieldManager(array $field): BaseField
	{
		return Factory::getManager($field);
	}

	protected function loadUserFieldById(int $fieldId): ?array
	{
		$field = \CUserTypeEntity::GetByID($fieldId);

		return is_array($field) ? $field : null;
	}

	protected function addUserFieldsRow(array $fields): Result
	{
		return RecyclebinUfTable::add($fields);
	}

	private function rollbackSave($connection, array $cleanupPlans): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (\Throwable)
		{
		}

		foreach ($cleanupPlans as $plan)
		{
			try
			{
				$plan['manager']->deleteCreatedFiles($plan['values']);
			}
			catch (\Throwable)
			{
			}
		}

		if (!$this->getId())
		{
			return;
		}

		try
		{
			RecyclebinDataTable::deleteByRecyclebinId($this->getId());
			RecyclebinFileTable::deleteByRecyclebinId($this->getId());
			RecyclebinUfTable::deleteByRecyclebinId($this->getId());
			RecyclebinTable::delete($this->getId());
		}
		catch (\Throwable)
		{
		}
	}

	private function finalizeUserFieldsRestore(string $method): Result
	{
		$result = new Result();
		$restorePlans = $this->richTextRestorePlans;
		if ($method === 'rollbackRestore')
		{
			$this->richTextRestorePlans = [];
		}
		foreach ($restorePlans as $restore)
		{
			try
			{
				$finalized = $restore['manager']->{$method}($restore['plan']);
			}
			catch (\Throwable)
			{
				return $result->addError(new Error(
					'Rich text restore finalization failed.',
					'RECYCLEBIN_RTF_RESTORE_FINALIZE_FAILED',
				));
			}
			if (!$finalized instanceof Result || !$finalized->isSuccess())
			{
				return $finalized instanceof Result
					? $result->addErrors($finalized->getErrors())
					: $result->addError(new Error(
						'Rich text restore finalization failed.',
						'RECYCLEBIN_RTF_RESTORE_FINALIZE_FAILED',
					));
			}
		}

		return $result;
	}
}
