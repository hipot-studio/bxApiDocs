<?php

namespace Bitrix\Crm\Service;

use Bitrix\Crm\Agent\Security\DynamicTypes\AttrConvertOptions;
use Bitrix\Crm\Attribute\FieldAttributeManager;
use Bitrix\Crm\Automation\Helper;
use Bitrix\Crm\Field;
use Bitrix\Crm\Field\Collection;
use Bitrix\Crm\Integration\BizProc\Starter\CrmStarter;
use Bitrix\Crm\Integration\BizProc\Starter\Dto\DocumentDto;
use Bitrix\Crm\Integration\BizProc\Starter\Dto\RunDataDto;
use Bitrix\Crm\Item;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Kanban\Entity;
use Bitrix\Crm\Multifield;
use Bitrix\Crm\Search\SearchContentBuilder;
use Bitrix\Crm\Search\SearchContentBuilderFactory;
use Bitrix\Crm\Security\Controller\DynamicItem;
use Bitrix\Crm\Service\Operation\Action;
use Bitrix\Crm\Statistics;
use Bitrix\Crm\UserField\Visibility\VisibilityManager;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Service\SystemField\HiddenRequiredFieldGuard;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ArgumentOutOfRangeException;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\EventManager;
use Bitrix\Main\InvalidOperationException;
use Bitrix\Main\ORM\Objectify\Values;
use Bitrix\Main\Result;
use Bitrix\Main\UserField\File\UiFileUploaderResultValidator;

abstract class Operation
{
	public const ERROR_CODE_ITEM_READ_ACCESS_DENIED = 'CRM_ITEM_READ_ACCESS_DENIED';
	public const ERROR_CODE_ITEM_ADD_ACCESS_DENIED = 'CRM_ITEM_ADD_ACCESS_DENIED';
	public const ERROR_CODE_ITEM_UPDATE_ACCESS_DENIED = 'CRM_ITEM_UPDATE_ACCESS_DENIED';
	public const ERROR_CODE_ITEM_DELETE_ACCESS_DENIED = 'CRM_ITEM_DELETE_ACCESS_DENIED';
	public const ERROR_CODE_ITEM_HAS_RUNNING_WORKFLOWS = 'CRM_ITEM_HAS_RUNNING_WORKFLOWS';

	public const ACTION_BEFORE_SAVE = 'beforeSave';
	public const ACTION_AFTER_SAVE = 'afterSave';

	public const DEFAULT_ACTION_SORT = 500;

	/** @var \CCrmBizProcHelper */
	protected $bizProcHelper = \CCrmBizProcHelper::class;
	/** @var Item */
	protected $itemBeforeSave;
	/** @var Item */
	protected $item;
	/** @var Operation\Settings */
	protected $settings;
	protected $fieldsCollection;
	protected $actions = [
		self::ACTION_BEFORE_SAVE => [],
		self::ACTION_AFTER_SAVE => [],
	];
	protected $bizProcEventType;

	protected $pullItem = [];
	protected $pullParams = [];
	private bool $duplicateCriteriaRegistered = false;

	/** @var FieldAttributeManager */
	protected $fieldAttributeManager = FieldAttributeManager::class;

	public function __construct(Item $item, Operation\Settings $settings, Collection $fieldsCollection = null)
	{
		$this->item = $item;
		$this->settings = $settings;
		$this->fieldsCollection = $fieldsCollection;
		Container::getInstance()->getLocalization()->loadMessages();
	}

	public function getItem(): Item
	{
		return $this->item;
	}

	protected function getItemIdentifier(): ?ItemIdentifier
	{
		if ($this->getItem()->isNew())
		{
			return null;
		}

		return ItemIdentifier::createByItem($this->getItem());
	}

	public function getItemBeforeSave(): ?Item
	{
		return $this->itemBeforeSave;
	}

	public function addAction(string $actionPlacement, Action $action, int $sort = self::DEFAULT_ACTION_SORT): self
	{
		if (
			$actionPlacement !== static::ACTION_BEFORE_SAVE
			&& $actionPlacement !== static::ACTION_AFTER_SAVE
		)
		{
			throw new ArgumentOutOfRangeException('actionPlacement');
		}

		while (isset($this->actions[$actionPlacement][$sort]))
		{
			$sort++;
		}

		$this->actions[$actionPlacement][$sort] = $action;

		return $this;
	}

	public function removeAction(string $actionPlacement, string $actionClassName): self
	{
		foreach ($this->actions[$actionPlacement] as $index => $action)
		{
			if (get_class($action) === $actionClassName)
			{
				unset($this->actions[$actionPlacement][$index]);
			}
		}

		return $this;
	}

	public function launch(): Result
	{
		return $this->launchCore();
	}

	private function prepareCoreSave(bool &$saveStarted): Result
	{
		if (!$this->item->isNew())
		{
			$this->item->fill();
		}
		$checkResult = $this->preSaveChecks();
		if ($checkResult)
		{
			return $checkResult;
		}
		$this->itemBeforeSave = clone $this->item;
		$this->duplicateCriteriaRegistered = false;
		$saveStarted = true;

		return $this->saveWithDuplicateCriteria();
	}

	protected function launchCore(): Result
	{
		$saveStarted = false;
		try
		{
			$result = $this->runSave(function () use (&$saveStarted): Result {
				return $this->prepareCoreSave($saveStarted);
			});
		}
		finally
		{
			$this->item->clearSaveContexts();
		}
		if (!$saveStarted)
		{
			$this->sendAnalytics($result);

			return $result;
		}

		if ($result->isSuccess())
		{
			$this->updateSearchIndexes();
			$this->updateDuplicates();

			$this->updateCounters();

			if ($this->isClearItemCategoryCacheNeeded())
			{
				$this->clearItemCategoryCache();
			}
			if ($this->isClearItemStageCacheNeeded())
			{
				$this->clearItemStageCache();
			}
		}

		if (
			$result->isSuccess()
			&& $this->isActivitiesAutocompletionEnabled()
			&& !empty($this->getActivityProvidersToAutocomplete())
		)
		{
			$autocompletionResult = $this->autocompleteActivities();
			if (!$autocompletionResult->isSuccess())
			{
				$result->addErrors($autocompletionResult->getErrors());
			}
		}

		$statisticsFacade = $this->getStatisticsFacade();
		if ($result->isSuccess() && !is_null($statisticsFacade))
		{
			$registerStatisticsResult = $this->registerStatistics($statisticsFacade);
			if (!$registerStatisticsResult->isSuccess())
			{
				$result->addErrors($registerStatisticsResult->getErrors());
			}
		}

		if ($result->isSuccess() && $this->isSaveToHistoryEnabled())
		{
			$saveToHistoryResult = $this->saveToHistory();
			if (!$saveToHistoryResult->isSuccess())
			{
				$result->addErrors($saveToHistoryResult->getErrors());
			}
		}

		if ($result->isSuccess() && $this->isSaveToTimelineEnabled())
		{
			$this->createTimelineRecord();
		}

		if ($result->isSuccess() && $this->isAfterSaveActionsEnabled())
		{
			$actionsResult = $this->processActions(static::ACTION_AFTER_SAVE);
			if (!$actionsResult->isSuccess())
			{
				$result->addErrors($actionsResult->getErrors());
			}
		}

		if ($result->isSuccess())
		{
			if (
				$this->getItem()->isStagesEnabled()
				|| $this->getContext()->getItemOption('VIEW_MODE') === \Bitrix\Crm\Kanban\ViewMode::MODE_ACTIVITIES
			)
			{
				$this->createToDoActivity();
			}
			$this->preparePullEvent();
			$this->sendPullEvent();
		}

		if (!$result->isSuccess())
		{
			$this->sendAnalytics($result);

			return $result;
		}

		$factory = Container::getInstance()->getFactory($this->getItem()->getEntityTypeId());
		$isRecurringItem = $factory?->isRecurringSupported() && $this->getItem()->getIsRecurring();

		if ($isRecurringItem)
		{
			$this->sendAnalytics($result);

			return $result;
		}

		if ($this->isBizProcEnabled())
		{
			$bizProcResult = $this->runBizProc();
			// if (!$bizProcResult->isSuccess())
			// {
			// 	$result->addErrors($bizProcResult->getErrors());
			// }
		}

		if ($this->isAutomationEnabled())
		{
			$eventType = $this->item->getEntityEventName('OnAfterUpdate');
			$eventId = EventManager::getInstance()->addEventHandler(
				'crm',
				$eventType,
				[$this, 'updateItemFromUpdateEvent'],
			);
			$automationResult = $this->runAutomation();
			// if (!$automationResult->isSuccess())
			// {
			// 	$result->addErrors($automationResult->getErrors());
			// }
			EventManager::getInstance()->removeEventHandler('crm', $eventType, $eventId);
		}

		$this->sendAnalytics($result);

		return $result;
	}

	protected function runSave(callable $save): Result
	{
		return $save();
	}

	private function saveWithDuplicateCriteria(): Result
	{
		$preparation = $this->prepareItemSave();
		if ($preparation !== null && !$preparation->isSuccess())
		{
			return $preparation;
		}
		$this->itemBeforeSave = clone $this->item;
		try
		{
			$result = $this->save();
		}
		finally
		{
			$this->item->clearSaveContexts();
		}

		if ($result->isSuccess() && $this->isFieldProcessionEnabled())
		{
			$processFieldsResult = $this->processFieldsAfterSave();
			if (!$processFieldsResult->isSuccess())
			{
				$result->addErrors($processFieldsResult->getErrors());
			}
		}

		if ($result->isSuccess())
		{
			$completion = $this->afterItemSave();
			if (!$completion->isSuccess())
			{
				return $completion;
			}
			$this->invalidateV2ItemCache();
			$this->updatePermissions();

			if ($this->shouldRegisterDuplicateCriteriaBeforeEffects())
			{
				$this->registerDuplicateCriteria();
				$this->duplicateCriteriaRegistered = true;
			}
			$result->addErrors($this->synchronizeAfterSave()->getErrors());
		}

		return $result;
	}

	/**
	 * Drops this item's entry from the V2 provider cache after a successful save. Every legacy
	 * write (add/update/delete/copy/restore/import/conversion) passes through launch(), so this
	 * single point keeps V2 cached reads consistent with data changed outside V2 Commands.
	 * Must stay cheap and must never break the legacy operation flow.
	 */
	protected function invalidateV2ItemCache(): void
	{
		try
		{
			$id = (int)$this->item->getId();
			$entityTypeId = (int)$this->item->getEntityTypeId();
			if ($id > 0 && \Bitrix\Crm\V2\Public\EntityType::isValid($entityTypeId))
			{
				\Bitrix\Crm\V2\Internal\Service\ItemCache::getInstance()->invalidate(
					\Bitrix\Crm\V2\Public\EntityType::fromId($entityTypeId),
					$id,
				);
			}
		}
		catch (\Throwable)
		{
			// V2 cache invalidation is best-effort; the legacy write result must not depend on it.
		}
	}

	abstract public function checkAccess(): Result;

	public function processFieldsWithPermissions(): Result
	{
		$result = new Result();

		if (!$this->fieldsCollection)
		{
			return $result;
		}

		$userPermissions = Container::getInstance()->getUserPermissions($this->getContext()->getUserId());

		foreach ($this->fieldsCollection as $field)
		{
			if ($this->item->isFieldDisabled($field->getName()))
			{
				continue;
			}

			$fieldResult = $field->processWithPermissions($this->item, $userPermissions);
			if (!$fieldResult->isSuccess())
			{
				$result->addErrors($fieldResult->getErrors());
			}
		}

		return $result;
	}

	/**
	 * Invoke Field::process() on each field from $this->fieldsCollection and collect errors.
	 *
	 * @return Result
	 */
	public function processFieldsBeforeSave(): Result
	{
		$result = new Result();
		if (!$this->fieldsCollection)
		{
			return $result;
		}

		foreach ($this->fieldsCollection as $field)
		{
			if (!$this->shouldProcessField($field, false))
			{
				continue;
			}
			$fieldResult = $field->process($this->item, $this->getContext());
			$result->addErrors($fieldResult->getErrors());
		}

		return $result;
	}

	protected function shouldProcessField(Field $field, bool $afterSave): bool
	{
		return !$this->item->isFieldDisabled($field->getName());
	}

	/**
	 * It is not always necessary to check that required fields are not empty.
	 * During update it is necessary only if stage changed on the same category.
	 *
	 * This method return true if only changed required fields should be checked on emptiness.
	 *
	 * @return bool
	 */
	protected function isCheckRequiredOnlyChanged(): bool
	{
		return false;
	}

	/**
	 * Sometimes we need to skip the required check only for user fields that are marked as MANDATORY on
	 * User Field declaration level, while stage-dependent system and user fields should still be checked for emptiness
	 *
	 * Returns false if required check should be skipped for not-stage-dependent-required user fields
	 *
	 * @return bool
	 */
	protected function isCheckRequiredByAttributeUserFields(): bool
	{
		return true;
	}

	/**
	 * This method checks that user fields filled properly according to their types and settings.
	 * Also here checks that required fields are not empty.
	 *
	 * @return Result
	 */
	public function checkFields(): Result
	{
		$requiredFields = $this->getRequiredFields();
		if (empty($requiredFields))
		{
			return new Result();
		}

		$factory = Container::getInstance()->getFactory($this->item->getEntityTypeId());
		if (!$factory)
		{
			throw new InvalidOperationException('Factory not found');
		}

		return $this->checkRequiredFields($requiredFields, $factory);
	}

	/**
	 * Checks that required fields are not empty, ignoring the given field names.
	 *
	 * Same required-fields logic as checkFields(), but lets a caller validate the item before a
	 * side effect (e.g. inline client creation) by excluding client binding fields, whose
	 * requiredness is verified by launch() after the client is bound.
	 *
	 * @param string[] $excludedFieldNames
	 * @return Result
	 */
	public function checkRequiredFieldsExcept(array $excludedFieldNames): Result
	{
		if (!$this->isCheckFieldsEnabled())
		{
			return new Result();
		}

		$requiredFields = array_diff($this->getRequiredFields(), $excludedFieldNames);
		if (empty($requiredFields))
		{
			return new Result();
		}

		$factory = Container::getInstance()->getFactory($this->item->getEntityTypeId());
		if (!$factory)
		{
			throw new InvalidOperationException('Factory not found');
		}

		return $this->checkRequiredFields($requiredFields, $factory);
	}

	final public function getRequiredFields(): array
	{
		if (empty($this->fieldsCollection))
		{
			return [];
		}

		$requiredFields = [];

		if (
			$this->getItem()->getEntityTypeId() === \CCrmOwnerType::Lead
			&& $this->getItem()->hasField(Item::FIELD_NAME_IS_RETURN_CUSTOMER)
			&& $this->getItem()->getIsReturnCustomer()
		)
		{
			$notDisplayedFields = [
				Item::FIELD_NAME_HONORIFIC,
				Item::FIELD_NAME_LAST_NAME,
				Item::FIELD_NAME_NAME,
				Item::FIELD_NAME_SECOND_NAME,
				Item::FIELD_NAME_BIRTHDATE,
				Item::FIELD_NAME_POST,
				Item\Lead::FIELD_NAME_COMPANY_TITLE,
				'ADDRESS',
				Multifield\Type\Phone::ID,
				Multifield\Type\Email::ID,
				Multifield\Type\Web::ID,
				Multifield\Type\Im::ID,
			];
		}
		else
		{
			$notDisplayedFields = [];
		}

		foreach ($this->fieldsCollection as $field)
		{
			$fieldName = $field->getName();

			if ($this->item->isFieldDisabled($fieldName))
			{
				continue;
			}

			if ($field->isRequired())
			{
				if (
					$field->isUserField()
					&& (!$this->isCheckRequiredUserFields() || !$this->isCheckRequiredByAttributeUserFields())
				)
				{
					continue;
				}
				$requiredFields[] = $fieldName;
			}
			if (!$field->isDisplayed())
			{
				$notDisplayedFields[] = $fieldName;
			}
		}

		$factory = Container::getInstance()->getFactory($this->item->getEntityTypeId());
		if (!$factory)
		{
			throw new InvalidOperationException('Factory not found');
		}
		if ($this->isCheckRequiredUserFields())
		{
			$requiredFields = array_merge($requiredFields, $this->getStageDependantRequiredFields($factory));
		}

		if ($this->isCheckRequiredOnlyChanged())
		{
			$changedFields = [];
			$submittedFieldNames = $this->getSubmittedFieldNames();
			foreach ($requiredFields as $fieldName)
			{
				if (in_array($fieldName, $submittedFieldNames, true))
				{
					$changedFields[] = $fieldName;
				}
				elseif ($this->item->hasField($fieldName) && $this->item->isChanged($fieldName))
				{
					$changedFields[] = $fieldName;
				}
				elseif (Multifield\TypeRepository::isTypeDefined($fieldName) && $this->item->hasField(Item::FIELD_NAME_FM))
				{
					$actualOfThisType = $this->item->remindActual(Item::FIELD_NAME_FM)->filterByType($fieldName);
					$currentOfThisType = $this->item->getFm()->filterByType($fieldName);

					if (!$currentOfThisType->isEqualTo($actualOfThisType))
					{
						$changedFields[] = $fieldName;
					}
				}
			}

			$requiredFields = $changedFields;
		}

		$requiredFields = array_diff($requiredFields, $notDisplayedFields);

		$filteredFields = $this->getItem()->getFilteredUserFields();
		if (isset($filteredFields))
		{
			$requiredFields = array_filter($requiredFields, static function ($fieldName) use ($filteredFields) {
				return mb_substr($fieldName, 0, 3) !== 'UF_' || in_array($fieldName, $filteredFields);
			});
		}

		$requiredFields = VisibilityManager::filterNotAccessibleFields(
			$this->item->getEntityTypeId(),
			$requiredFields,
			VisibilityManager::getUserAccessCodes($this->getContext()->getUserId()),
		);

		return array_unique(array_diff($requiredFields, $notDisplayedFields));
	}

	/**
	 * Check that required fields are filled.
	 *
	 * @param string[] $requiredFields - required field names.
	 * @param Factory $factory
	 * @return Result
	 */
	public function checkRequiredFields(array $requiredFields, Factory $factory): Result
	{
		/**
		 * we can`t pass required attribute into collection for 2 reasons:
		 * - we would have to clone fieldsCollection entirely, because it is entity-dependant, and not item-specific.
		 * - we would have to separate checking required fields from processAttributes() to another method,
		 *   to call it after processLogic, because stage can be changed during processLogic()
		 **/

		$result = new Result();
		$dependantFieldNames = $factory->getDependantFieldsMap();

		foreach ($requiredFields as $fieldName)
		{
			$field = $this->fieldsCollection->getField($fieldName);
			if ($field && $field->isItemValueEmpty($this->item))
			{
				$result->addError($field::getRequiredEmptyError($fieldName, $field->getTitle()));
			}
			elseif ($field && $field->getType() === Field::TYPE_FILE && $field->isUserField())
			{
				// deleted files in required fields must be interpreted as empty value
				$deletedFileIds = (new UiFileUploaderResultValidator($field->getUserField()))->getDeletedFileIdsFromRequest();
				$currentValue = $this->item->get($fieldName);
				if (is_array($currentValue))
				{
					if ($field->isValueEmpty(array_diff($currentValue, $deletedFileIds)))
					{
						$result->addError($field::getRequiredEmptyError($fieldName, $field->getTitle()));
					}
				}
				elseif (in_array($currentValue, $deletedFileIds, false))
				{
					$result->addError($field::getRequiredEmptyError($fieldName, $field->getTitle()));
				}
			}
			elseif (isset($dependantFieldNames[$fieldName]))
			{
				$emptyValuesCount = 0;
				foreach ($dependantFieldNames[$fieldName] as $dependantFieldName)
				{
					$dependantField = $this->fieldsCollection->getField($dependantFieldName);
					if (
						$dependantField
						&& $this->item->hasField($dependantFieldName)
						&& $dependantField->isValueEmpty($this->item->get($dependantFieldName))
					)
					{
						$emptyValuesCount++;
					}
				}

				if ($emptyValuesCount >= count ($dependantFieldNames[$fieldName]))
				{
					$result->addError(Field::getRequiredEmptyError($fieldName, $factory->getFieldCaption($fieldName)));
				}
			}
			elseif (
				Multifield\TypeRepository::isTypeDefined($fieldName)
				&& $this->item->hasField(Item::FIELD_NAME_FM)
				&& count($this->item->getFm()->filterByType($fieldName)) <= 0
			)
			{
				$result->addError(
					Field::getRequiredEmptyError(
						$fieldName,
						Multifield\TypeRepository::getTypeCaption($fieldName),
					)
				);
			}
		}

		return $this->withHiddenRequiredFieldsConcealed($result);
	}

	/**
	 * @see \Bitrix\Crm\Service\Operation\TransactionWrapper::runBizProc() - copy-paste
	 */
	protected function runBizProc(): Result
	{
		$result = new Result();

		$starter = null;
		try
		{
			$starter = new CrmStarter(new DocumentDto($this->item->getEntityTypeId(), $this->item->getId()));
		}
		catch (ArgumentException $exception)
		{
			$result->addError(new Error($exception->getMessage()));
		}

		if (is_int($this->bizProcEventType) && $starter)
		{
			$request = Application::getInstance()->getContext()->getRequest();
			$data = $request->getPost('data');
			$workflowParameters = $data['bizproc_parameters'] ?? null;

			$scope = $this->getContext()->getScope() === Context::SCOPE_AUTOMATION ? CrmStarter::AUTOMATION_SCOPE : '';
			if ($this->getContext()->getScope() === Context::SCOPE_REST)
			{
				$scope = CrmStarter::REST_SCOPE;
			}

			$runResult = $starter->runProcess(
				new RunDataDto(
					actualFields: Helper::prepareCompatibleData(
						$this->itemBeforeSave->getEntityTypeId(),
						$this->itemBeforeSave->getCompatibleData(Values::CURRENT)
					),
					previousFields: Helper::prepareCompatibleData(
						$this->itemBeforeSave->getEntityTypeId(),
						$this->itemBeforeSave->getCompatibleData(Values::ACTUAL)
					),
					userId: $this->resolveAutomationInitiatorUserId(),
					parameters: is_array($workflowParameters) || is_string($workflowParameters) ? $workflowParameters : null,
					scope: $scope,
					categoryId: $this->item->isCategoriesSupported() ? $this->item->getCategoryId() : null,
				),
				$this->bizProcEventType,
			);
			$result->addErrors($runResult->getErrors());
		}

		return $result;
	}

	/**
	 * @see \Bitrix\Crm\Service\Operation\TransactionWrapper::runAutomation()
	 */
	protected function runAutomation(): Result
	{
		$result = new Result();

		$scope = $this->getContext()->getScope() === Context::SCOPE_AUTOMATION ? CrmStarter::AUTOMATION_SCOPE : '';
		if ($this->getContext()->getScope() === Context::SCOPE_REST)
		{
			$scope = CrmStarter::REST_SCOPE;
		}

		$starter = null;
		try
		{
			$starter = new CrmStarter(new DocumentDto($this->item->getEntityTypeId(), $this->item->getId()));
		}
		catch (ArgumentException $exception)
		{
			$result->addError(new Error($exception->getMessage()));
		}

		$runData = null;
		if ($starter)
		{
			$runData = new RunDataDto(
				actualFields: Helper::prepareCompatibleData(
					$this->itemBeforeSave->getEntityTypeId(),
					$this->itemBeforeSave->getCompatibleData(Values::CURRENT)
				),
				previousFields: Helper::prepareCompatibleData(
					$this->itemBeforeSave->getEntityTypeId(),
					$this->itemBeforeSave->getCompatibleData(Values::ACTUAL)
				),
				userId: $this->resolveAutomationInitiatorUserId(),
				scope: $scope,
			);
		}

		return $result->setData(['runData' => $runData, 'newStarter' => $starter, 'starter' => null]);
	}

	/**
	 * Returns the user who initiated the change for the automation or bizproc
	 * workflow being launched. Robots and workflow activities inherit this user
	 * as the author of their own changes, so in non-interactive scopes, where
	 * the ambient user is not the actor, the launch goes without an initiator
	 * and falls back to the system user.
	 */
	public function resolveAutomationInitiatorUserId(): int
	{
		$context = $this->getContext();

		return $context->isNonInteractiveScope() ? 0 : $context->getUserId();
	}

	abstract protected function save(): Result;

	public function processFieldsAfterSave(): Result
	{
		$result = new Result();
		$isChanged = false;
		if ($this->fieldsCollection)
		{
			foreach ($this->fieldsCollection as $field)
			{
				if (!$this->shouldProcessField($field, true))
				{
					continue;
				}

				$fieldResult = $field->processAfterSave($this->itemBeforeSave, $this->item, $this->getContext());
				if (!$fieldResult->isSuccess())
				{
					$result->addErrors($fieldResult->getErrors());
				}
				elseif ($fieldResult->hasNewValues())
				{
					foreach($fieldResult->getNewValues() as $fieldName => $value)
					{
						$this->item->set($fieldName, $value);
					}
					$isChanged = true;
				}
			}
		}

		if ($isChanged)
		{
			$saveAfterSaveResult = $this->save();
			if (!$saveAfterSaveResult->isSuccess())
			{
				$result->addErrors($saveAfterSaveResult->getErrors());
			}
		}

		return $result;
	}

	//region Settings
	/**
	 * Returns an object that describes a configuration of this Operation
	 *
	 * @return Operation\Settings
	 */
	public function exportSettings(): Operation\Settings
	{
		return $this->settings;
	}

	/**
	 * Set a new settings object that describes a configuration of this Operation
	 *
	 * @param Operation\Settings $settings
	 *
	 * @return $this
	 */
	public function importSettings(Operation\Settings $settings): self
	{
		$this->settings = $settings;

		return $this;
	}

	/**
	 * Returns a Context object from the current settings
	 *
	 * @return Context
	 */
	public function getContext(): Context
	{
		return $this->settings->getContext();
	}

	/**
	 * Sets a new Context object to the current settings
	 *
	 * @param Context $context
	 *
	 * @return $this
	 */
	public function setContext(Context $context): self
	{
		$this->settings->setContext($context);

		return $this;
	}

	public function getStatisticsFacade(): ?Statistics\OperationFacade
	{
		return $this->settings->getStatisticsFacade();
	}

	public function setStatisticsFacade(?Statistics\OperationFacade $statisticsFacade): self
	{
		$this->settings->setStatisticsFacade($statisticsFacade);

		return $this;
	}

	public function disableAllChecks(): self
	{
		$this->settings->disableAllChecks();

		return $this;
	}

	public function enableAutomation(): self
	{
		$this->settings->enableAutomation();

		return $this;
	}

	public function disableAutomation(): self
	{
		$this->settings->disableAutomation();

		return $this;
	}

	public function isAutomationEnabled(): bool
	{
		return $this->settings->isAutomationEnabled();
	}

	public function enableBizProc(): self
	{
		$this->settings->enableBizProc();

		return $this;
	}

	public function disableBizProc(): self
	{
		$this->settings->disableBizProc();

		return $this;
	}

	public function isBizProcEnabled(): bool
	{
		return $this->settings->isBizProcEnabled();
	}

	/**
	 * Marks the Operation as a system update so that internal modifications
	 * (e.g. last activity recalculation) do not change "modified by" / "modified time".
	 *
	 * @return $this
	 */
	public function markAsSystemUpdate(): self
	{
		$this->settings->markAsSystemUpdate();

		return $this;
	}

	protected function isSystemUpdate(): bool
	{
		return $this->settings->isSystemUpdate();
	}

	public function enableCheckAccess(): self
	{
		$this->settings->enableCheckAccess();

		return $this;
	}

	public function disableCheckAccess(): self
	{
		$this->settings->disableCheckAccess();

		return $this;
	}

	public function isCheckAccessEnabled(): bool
	{
		return $this->settings->isCheckAccessEnabled();
	}

	public function enableCheckLimits(): self
	{
		$this->settings->enableCheckLimits();

		return $this;
	}

	public function disableCheckLimits(): self
	{
		$this->settings->disableCheckLimits();

		return $this;
	}

	public function isCheckLimitsEnabled(): bool
	{
		return $this->settings->isCheckLimitsEnabled();
	}

	public function isCheckFieldsEnabled(): bool
	{
		return $this->settings->isCheckFieldsEnabled();
	}

	public function enableCheckFields(): self
	{
		$this->settings->enableCheckFields();

		return $this;
	}

	public function disableCheckFields(): self
	{
		$this->settings->disableCheckFields();

		return $this;
	}

	public function isCheckRequiredUserFields(): bool
	{
		return $this->settings->isCheckRequiredUserFields();
	}

	public function enableCheckRequiredUserFields(): self
	{
		$this->settings->enableCheckRequiredUserFields();

		return $this;
	}

	public function disableCheckRequiredUserFields(): self
	{
		$this->settings->disableCheckRequiredUserFields();

		return $this;
	}

	public function enableFieldProcession(): self
	{
		$this->settings->enableFieldProcession();

		return $this;
	}

	public function disableFieldProcession(): self
	{
		$this->settings->disableFieldProcession();

		return $this;
	}

	public function isFieldProcessionEnabled(): bool
	{
		return $this->settings->isFieldProcessionEnabled();
	}

	public function enableSaveToHistory(): self
	{
		$this->settings->enableSaveToHistory();

		return $this;
	}

	public function disableSaveToHistory(): self
	{
		$this->settings->disableSaveToHistory();

		return $this;
	}

	public function isSaveToHistoryEnabled(): bool
	{
		return $this->settings->isSaveToHistoryEnabled();
	}

	public function enableSaveToTimeline(): self
	{
		$this->settings->enableSaveToTimeline();

		return $this;
	}

	public function disableSaveToTimeline(): self
	{
		$this->settings->disableSaveToTimeline();

		return $this;
	}

	public function isSaveToTimelineEnabled(): bool
	{
		return $this->settings->isSaveToTimelineEnabled();
	}

	/**
	 * Exclude the specified items from being registered in this item's timeline as bound item
	 *
	 * @param ItemIdentifier[] $itemsToExclude
	 *
	 * @return $this
	 */
	public function excludeItemsFromTimelineRelationEventsRegistration(array $itemsToExclude): self
	{
		$this->settings->excludeItemsFromTimelineRelationEventsRegistration($itemsToExclude);

		return $this;
	}

	/**
	 * Get items that are excluded from being registered in this item's timeline as bound item
	 *
	 * @return ItemIdentifier[]
	 */
	public function getItemsThatExcludedFromTimelineRelationEventsRegistration(): array
	{
		return $this->settings->getItemsThatExcludedFromTimelineRelationEventsRegistration();
	}

	public function enableBeforeSaveActions(): self
	{
		$this->settings->enableBeforeSaveActions();

		return $this;
	}

	public function disableBeforeSaveActions(): self
	{
		$this->settings->disableBeforeSaveActions();

		return $this;
	}

	public function isBeforeSaveActionsEnabled(): bool
	{
		return $this->settings->isBeforeSaveActionsEnabled();
	}

	public function enableAfterSaveActions(): self
	{
		$this->settings->enableAfterSaveActions();

		return $this;
	}

	public function disableAfterSaveActions(): self
	{
		$this->settings->disableAfterSaveActions();

		return $this;
	}

	public function isAfterSaveActionsEnabled(): bool
	{
		return $this->settings->isAfterSaveActionsEnabled();
	}

	public function enableCheckWorkflows(): self
	{
		$this->settings->enableAfterSaveActions();

		return $this;
	}

	public function disableCheckWorkflows(): self
	{
		$this->settings->disableCheckWorkflows();

		return $this;
	}

	public function isCheckWorkflowsEnabled(): bool
	{
		return $this->settings->isCheckWorkflowsEnabled();
	}

	public function enableDeferredCleaning(): self
	{
		$this->settings->enableDeferredCleaning();

		return $this;
	}

	public function disableDeferredCleaning(): self
	{
		$this->settings->disableDeferredCleaning();

		return $this;
	}

	public function isDeferredCleaningEnabled(): bool
	{
		return $this->settings->isDeferredCleaningEnabled();
	}

	public function enableDuplicatesIndexInvalidation(): self
	{
		$this->settings->enableDuplicatesIndexInvalidation();

		return $this;
	}

	public function disableDuplicatesIndexInvalidation(): self
	{
		$this->settings->disableDuplicatesIndexInvalidation();

		return $this;
	}

	public function isDuplicatesIndexInvalidationEnabled(): bool
	{
		return $this->settings->isDuplicatesIndexInvalidationEnabled();
	}

	public function enableActivitiesAutocompletion(): self
	{
		$this->settings->enableActivitiesAutocompletion();

		return $this;
	}

	public function disableActivitiesAutocompletion(): self
	{
		$this->settings->disableActivitiesAutocompletion();

		return $this;
	}

	public function isActivitiesAutocompletionEnabled(): bool
	{
		return $this->settings->isActivitiesAutocompletionEnabled();
	}

	/**
	 * Returns ids of activity providers that should be autocompleted.
	 * Empty array as result means that no activities will be completed.
	 *
	 * @return string[]
	 */
	public function getActivityProvidersToAutocomplete(): array
	{
		return $this->settings->getActivityProvidersToAutocomplete();
	}

	/**
	 * @param string[] $providersIds
	 * @return $this
	 */
	public function setActivityProvidersToAutocomplete(array $providersIds): self
	{
		$this->settings->setActivityProvidersToAutocomplete($providersIds);

		return $this;
	}

	/**
	 * @return string[]
	 */
	public function getSubmittedFieldNames(): array
	{
		return $this->settings->getSubmittedFieldNames();
	}

	/**
	 * Names of fields that came from a form. A required field from this list is checked for emptiness
	 * even when only changed required fields are checked: an empty field sent again stays empty.
	 *
	 * @param string[] $fieldNames
	 * @return $this
	 */
	public function setSubmittedFieldNames(array $fieldNames): self
	{
		$this->settings->setSubmittedFieldNames($fieldNames);

		return $this;
	}
	//endregion

	protected function saveToHistory(): Result
	{
		return new Result();
	}

	protected function createTimelineRecord(): void
	{
	}

	protected function processActions(string $placementCode): Result
	{
		if (!empty($this->actions[$placementCode]))
		{
			ksort($this->actions[$placementCode]);

			/** @var Action $action */
			foreach($this->actions[$placementCode] as $action)
			{
				$action->setContext($this->getContext());

				if ($placementCode === static::ACTION_AFTER_SAVE)
				{
					$action->setItemBeforeSave($this->itemBeforeSave);
				}

				$actionResult = $action->process($this->item);
				if (!$actionResult->isSuccess())
				{
					return $actionResult;
				}
			}
		}

		return new Result();
	}

	protected function createToDoActivity(): void
	{
	}

	protected function sendPullEvent(): void
	{
	}

	protected function preparePullEvent(): void
	{
		$data = $this->getPullData();
		$entityName = \CCrmOwnerType::ResolveName($this->item->getEntityTypeId());

		$this->pullItem = Entity::getInstance($entityName)->createPullItem($data);

		$params = ['TYPE' => $entityName];
		if (isset($data['CATEGORY_ID']))
		{
			$params['CATEGORY_ID'] = $data['CATEGORY_ID'];
		}

		if ($this->keepCurrentUser())
		{
			$params['SKIP_CURRENT_USER'] = false;
		}

		$context = $this->getContext();
		$params['EVENT_ID'] = $context->getEventId();

		$this->pullParams = $params;
	}

	protected function getPullData(): array
	{
		return $this->getItem()->getCompatibleData();
	}

	/**
	 * In non-interactive scopes the change does not originate from the initiator's own tab, so that tab
	 * has to receive the pull event as well - otherwise its kanban keeps showing the stale state.
	 */
	protected function keepCurrentUser(): bool
	{
		return in_array(
			$this->getContext()->getScope(),
			[Context::SCOPE_AUTOMATION, Context::SCOPE_TASK, Context::SCOPE_AI],
			true
		);
	}

	protected function updatePermissions(): void
	{
		$userPermissions = Container::getInstance()->getUserPermissions($this->getContext()->getUserId());

		$permissionEntityType = \Bitrix\Crm\Category\PermissionEntityTypeHelper::getPermissionEntityTypeForItem($this->item);
		$securityRegisterOptions = (new \Bitrix\Crm\Security\Controller\RegisterOptions())
			->setEntityAttributes($userPermissions->item()->prepareItemPermissionAttributes($this->item))
		;

		$controller = \Bitrix\Crm\Security\Manager::resolveController($permissionEntityType);
		$controller->register(
				$permissionEntityType,
				$this->item->getId(),
				$securityRegisterOptions
			)
		;

		// While the conversion of the rights storage type is in progress, it is necessary to register the
		// rights in both controllers.
		if (
			AttrConvertOptions::getCurrentEntityTypeId() === $this->item->getEntityTypeId()
			&& !$controller instanceof DynamicItem
		)
		{
			try {
				$additionalController = new DynamicItem($this->item->getEntityTypeId());
				$additionalController->register(
					$permissionEntityType,
					$this->item->getId(),
					$securityRegisterOptions
				);
			}
			catch (\Exception $e)
			{
			}
		}
	}

	protected function updateSearchIndexes(): void
	{
		$filter = [
			'ID' => $this->item->getId(),
		];
		if (!$this->isCheckAccessEnabled())
		{
			$filter['CHECK_PERMISSIONS'] = 'N';
		}

		\CCrmSearch::UpdateSearch($filter, \CCrmOwnerType::ResolveName($this->item->getEntityTypeId()), true);

		$entityTypeId = $this->item->getEntityTypeId();
		$entityId = $this->item->getId();
		$indexer = Container::getInstance()->getDeferredSearchIndexer();
		// The mark is sticky: a marked entity is built from its final state anyway, whatever this save changed.
		if ($indexer->isMarked($entityTypeId, $entityId))
		{
			return;
		}

		$builder = SearchContentBuilderFactory::create($entityTypeId);
		if (!$this->isSearchContentRebuildNeeded($builder))
		{
			return;
		}

		$indexer->mark($entityTypeId, $entityId);
	}

	protected function isSearchContentRebuildNeeded(SearchContentBuilder $builder): bool
	{
		return true;
	}

	protected function updateDuplicates(): void
	{
		if (!$this->duplicateCriteriaRegistered)
		{
			$this->registerDuplicateCriteria();
		}
	}

	protected function registerDuplicateCriteria(): void
	{
	}

	protected function updateCounters(): void
	{
		$factory = Container::getInstance()->getFactory($this->item->getEntityTypeId());
		if (!$factory || !$factory->isCountersEnabled())
		{
			return;
		}

		$this->notifyCounterMonitor();
	}

	protected function notifyCounterMonitor(): void
	{
	}

	protected function getCounterMonitorSignificantFields(): array
	{
		$factory = Container::getInstance()->getFactory($this->item->getEntityTypeId());

		$fields = [
			Item::FIELD_NAME_ID,
			Item::FIELD_NAME_ASSIGNED,
			Item::FIELD_NAME_CATEGORY_ID,
		];

		if ($this->item->isStagesEnabled())
		{
			$fields[] = Item::FIELD_NAME_STAGE_ID;
		}

		return array_reduce($fields, static function(array $preparedFields, string $fieldName) use ($factory): array {
			if ($factory->isFieldExists($fieldName))
			{
				$preparedFields[$fieldName] = $factory->getEntityFieldNameByMap($fieldName);
			}

			return $preparedFields;
		}, []);
	}

	protected function getTypesOfCountersToReset(): array
	{
		$factory = Container::getInstance()->getFactory($this->item->getEntityTypeId());
		if ($factory)
		{
			return $factory->getCountersSettings()->getEnabledCountersTypes();
		}

		return [];
	}

	protected function autocompleteActivities(): Result
	{
		return new Result();
	}

	protected function registerStatistics(Statistics\OperationFacade $statisticsFacade): Result
	{
		return new Result();
	}

	/**
	 * Returns a list of names of fields that are required by FieldAttributeManager configs.
	 * Some fields can be required for a specified range of stages. Some are always required regardless of an item stage.
	 *
	 * @param Factory $factory
	 * @return string[]
	 */
	public function getStageDependantRequiredFields(Factory $factory): array
	{
		$fieldsData = $this->fieldAttributeManager::getList(
			$this->item->getEntityTypeId(),
			$this->fieldAttributeManager::getItemConfigScope($this->item)
		);

		if ($this->item->isStagesEnabled() && $this->fieldAttributeManager::isPhaseDependent())
		{
			$categoryId = $this->item->isCategoriesSupported() ? $this->item->getCategoryId() : null;
			$stages = $factory->getStages($categoryId);
			$requiredFields = $this->fieldAttributeManager::processFieldsForStages(
				$fieldsData,
				$stages,
				$this->item->getStageId(),
			);
		}
		else
		{
			$requiredFields = $this->fieldAttributeManager::extractNamesOfAlwaysRequiredFields($fieldsData);
		}

		// for some reason field names returned from FieldAttributeManager can be different from those in item
		static $aliases = [
			'OBSERVER' => Item::FIELD_NAME_OBSERVERS,
		];

		$requiredFields = array_map(fn(string $fieldName) => $aliases[$fieldName] ?? $fieldName, $requiredFields);

		return VisibilityManager::filterNotAccessibleFields(
			$this->item->getEntityTypeId(),
			$requiredFields,
			VisibilityManager::getUserAccessCodes($this->getContext()->getUserId()),
		);
	}

	/**
	 * A required system field hidden from the user of the context stays required of them (API-08): when it
	 * is empty, the save is refused with one error that names no field, instead of the error of the field
	 * the user can neither see nor fill in. The errors of the fields they see are kept as they are.
	 *
	 * The reader is the user of the context, whether the access is checked or not: a list or a conversion
	 * acting for the user checks the rights on its own and still writes for them. A context without a user
	 * has nobody to hide anything from, so a system scenario gets the errors the way it did before; robots
	 * and business processes do not check the required fields at all. The settings are read only when a
	 * required field is actually empty.
	 */
	/**
	 * Replaces the errors of the empty required fields hidden from the user by the one refusal of the guard.
	 * A caller that adds errors of required fields after checkRequiredFields() passes the merged result here.
	 */
	public function withHiddenRequiredFieldsConcealed(Result $result): Result
	{
		if ($result->isSuccess())
		{
			return $result;
		}

		$categoryId = $this->item->isCategoriesSupported() ? $this->item->getCategoryId() : null;
		$errors = (new HiddenRequiredFieldGuard())->concealRequiredErrors(
			$result->getErrors(),
			$this->item->getEntityTypeId(),
			$categoryId === null ? null : [$categoryId],
			$this->getContext()->getUserId(),
			NameDictionary::Canonical,
		);

		return (new Result())->addErrors($errors);
	}

	/**
	 * @param Result $original
	 * @param string $newClass Must be a subclass of Result
	 *
	 * @return Result
	 * @throws ArgumentException
	 */
	protected function changeResultClass(Result $original, string $newClass): Result
	{
		if (!is_a($newClass, Result::class, true))
		{
			throw new ArgumentException('New class should be a subclass of Result', 'newClass');
		}

		if (is_a($original, $newClass))
		{
			return $original;
		}

		/** @var Result $newResult */
		$newResult = new $newClass();
		if (!$original->isSuccess())
		{
			$newResult->addErrors($original->getErrors());
		}
		if (!empty($original->getData()))
		{
			$newResult->setData($original->getData());
		}

		return $newResult;
	}

	/**
	 * Return true if item has been changed.
	 *
	 * @return bool
	 */
	public function isItemChanged(): bool
	{
		return true;
	}

	/**
	 * Check running workflows and abort operation if needed.
	 *
	 * @return Result
	 */
	public function checkRunningWorkflows(): Result
	{
		return new Result();
	}

	protected function checkLimits(): Result
	{
		return new Result();
	}

	public function updateItemFromUpdateEvent(Event $event): void
	{
		$item = $event->getParameter('object');
		if ($item->getId() === $this->item->getId())
		{
			$factory = Container::getInstance()->getFactory($this->item->getEntityTypeId());
			if ($factory)
			{
				$this->item = $factory->getItemByEntityObject($item);
			}
		}
	}

	protected function isClearItemCategoryCacheNeeded(): bool
	{
		return false;
	}

	protected function clearItemCategoryCache(): void
	{
		$factory = Container::getInstance()->getFactory($this->item->getEntityTypeId());
		if ($factory && $factory->isCategoriesSupported())
		{
			$factory->clearItemCategoryCache($this->item->getId());
		}
	}

	protected function isClearItemStageCacheNeeded(): bool
	{
		return false;
	}

	protected function clearItemStageCache(): void
	{
		$factory = Container::getInstance()->getFactory($this->item->getEntityTypeId());
		if ($factory && $factory->isStagesEnabled())
		{
			$factory->clearItemStageCache($this->item->getId());
		}
	}

	protected function preSaveChecks(): ?Result
	{
		if ($this->isCheckLimitsEnabled())
		{
			$checkLimitsResult = $this->checkLimits();
			if (!$checkLimitsResult->isSuccess())
			{
				return $checkLimitsResult;
			}
		}

		if ($this->isCheckAccessEnabled())
		{
			$checkAccessResult = $this->checkAccess();
			if (!$checkAccessResult->isSuccess())
			{
				return $checkAccessResult;
			}

			$processFieldsResult = $this->processFieldsWithPermissions();
			if (!$processFieldsResult->isSuccess())
			{
				return $processFieldsResult;
			}
		}

		if ($this->isCheckWorkflowsEnabled())
		{
			$checkWorkflowsResult = $this->checkRunningWorkflows();
			if (!$checkWorkflowsResult->isSuccess())
			{
				return $checkWorkflowsResult;
			}
		}

		if ($this->isFieldProcessionEnabled())
		{
			$processFieldsResult = $this->processFieldsBeforeSave();
			if (!$processFieldsResult->isSuccess())
			{
				return $processFieldsResult;
			}
		}

		if ($this->isCheckFieldsEnabled())
		{
			$checkFieldsResult = $this->checkFields();
			if (!$checkFieldsResult->isSuccess())
			{
				return $checkFieldsResult;
			}
		}

		$preparation = $this->beforeItemSave();
		if (!$preparation->isSuccess())
		{
			return $preparation;
		}

		if ($this->isItemChanged() && $this->isBeforeSaveActionsEnabled())
		{
			$actionsResult = $this->processActions(static::ACTION_BEFORE_SAVE);
			if (!$actionsResult->isSuccess())
			{
				return $actionsResult;
			}
		}

		// no changes - no actions
		if (!$this->isItemChanged() && !$this->hasPendingChanges())
		{
			$this->resetModificationStampFields();
			return new Result();
		}

		// A system update (e.g. last activity recalculation) must not pollute
		// "modified by" / "modified time" when only service fields were changed.
		if ($this->isSystemUpdate() && $this->areOnlyServiceFieldsChanged())
		{
			$this->resetModificationStampFields();
		}

		return null;
	}

	/**
	 * Returns true if all changed fields are considered service-only
	 * (i.e. internal, non-user-facing). The base implementation always returns
	 * false; Update operation overrides it to whitelist last activity fields.
	 */
	protected function areOnlyServiceFieldsChanged(): bool
	{
		return false;
	}

	/**
	 * Modification stamp fields auto-filled by the update pipeline on every
	 * save; reset together when an update must not count as a user
	 * modification. Shared with the service-fields whitelist of the Update
	 * operation.
	 */
	protected function getModificationStampFieldNames(): array
	{
		return [
			Item::FIELD_NAME_UPDATED_TIME,
			Item::FIELD_NAME_UPDATED_BY,
		];
	}

	private function resetModificationStampFields(): void
	{
		foreach ($this->getModificationStampFieldNames() as $fieldName)
		{
			$this->item->reset($fieldName);
		}
	}

	protected function sendAnalytics(Result $result): void
	{
	}

	/**
	 * Initiator to write into the analytics event, or null when the operation cannot name one.
	 *
	 * Only scopes where an employee really triggered the action report an actor. Public entry
	 * points (crm forms, open lines) run under a manual-scope context carrying the responsible
	 * employee, and reporting them would turn a visitor request into that employee's activity.
	 */
	protected function getAnalyticsActorId(): ?int
	{
		$scopesWithKnownActor = [
			Context::SCOPE_AUTOMATION,
			Context::SCOPE_REST,
			Context::SCOPE_AI,
		];

		$context = $this->getContext();

		return in_array($context->getScope(), $scopesWithKnownActor, true)
			? $context->getUserId()
			: null
		;
	}

	protected function prepareItemSave(): ?Result
	{
		return null;
	}

	protected function beforeItemSave(): Result
	{
		return new Result();
	}

	protected function afterItemSave(): Result
	{
		return new Result();
	}

	protected function hasPendingChanges(): bool
	{
		return false;
	}

	protected function shouldRegisterDuplicateCriteriaBeforeEffects(): bool
	{
		return false;
	}

	protected function synchronizeAfterSave(): Result
	{
		return new Result();
	}

	protected function shouldUseDeferredDuplicateRegistration(): bool
	{
		return true;
	}
}
