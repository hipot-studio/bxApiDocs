<?php

namespace Bitrix\Crm\Controller;

use Bitrix\Crm\AutomatedSolution\CapabilityAccessChecker;
use Bitrix\Crm\AutomatedSolution\Entity\AutomatedSolutionTable;
use Bitrix\Crm\AutomatedSolution\Support\Address;
use Bitrix\Crm\AutomatedSolution\Support\CustomSectionsSnapshot;
use Bitrix\Crm\AutomatedSolution\Support\IntranetQueries;
use Bitrix\Crm\Feature;
use Bitrix\Crm\Feature\SmartProcessStartForms;
use Bitrix\Crm\Integration;
use Bitrix\Crm\Model\Dynamic;
use Bitrix\Crm\Model\Dynamic\TypeTable;
use Bitrix\Crm\Relation;
use Bitrix\Crm\Relation\Collection;
use Bitrix\Crm\RelationIdentifier;
use Bitrix\Crm\Restriction\RestrictionManager;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\StartCatalog\FormResolver;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\Service\UserPermissions\ConfigurationCallSite;
use Bitrix\Crm\Service\UserPermissions\ConfigurationScope;
use Bitrix\Crm\UserField\UserFieldManager;
use Bitrix\Crm\V2\Internal\Service\Hub\DescriptionNormalizer;
use Bitrix\Main\Engine\AutoWire\ExactParameter;
use Bitrix\Main\Engine\Response\Converter;
use Bitrix\Main\Engine\Response\DataType\Page;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\UI\PageNavigation;

class Type extends Base
{
	public function getAutoWiredParameters(): array
	{
		$params = parent::getAutoWiredParameters();

		$params[] = new ExactParameter(
			Dynamic\Type::class,
			'type',
			function($className, $id)
			{
				$id = (int)$id;
				$type = Container::getInstance()->getType($id);

				if (!$type || \CCrmOwnerType::isDynamicTypeBasedStaticEntity($type->getEntityTypeId()))
				{
					$this->addError(new Error(Loc::getMessage('CRM_TYPE_TYPE_NOT_FOUND')));
					return null;
				}

				return $type;
			}
		);

		return $params;
	}

	public function fieldsAction(): ?array
	{
		$userPermissions = Container::getInstance()->getUserPermissions($this->getCurrentUser()->getId());
		$hasPermissions = $userPermissions->configuration()->canManageDynamicTypes(
			ConfigurationCallSite::TypeControllerRead,
			ConfigurationScope::ofDynamicTypeTarget(null),
		);
		if (!$hasPermissions)
		{
			$this->addError(ErrorCode::getAccessDeniedError());
			return null;
		}
		$fieldsInfo = TypeTable::getFieldsInfo();

		return [
			'fields' => $this->prepareFieldsInfo($fieldsInfo),
		];
	}

	public function getAction(Dynamic\Type $type): ?array
	{
		$userPermissions = Container::getInstance()->getUserPermissions($this->getCurrentUser()->getId());
		if (
			!$userPermissions->isAdminForEntity($type->getEntityTypeId())
			&& !$userPermissions->entityType()->canReadItems($type->getEntityTypeId())
			&& !$userPermissions->configuration()->canManageDynamicTypes(
				ConfigurationCallSite::DynamicTypePermissions,
				ConfigurationScope::ofEntityType($type->getEntityTypeId()),
			)
		)
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}

		return [
			'type' => $type->jsonSerialize(),
		];
	}

	public function getByEntityTypeIdAction(int $entityTypeId): ?array
	{
		$userPermissions = Container::getInstance()->getUserPermissions($this->getCurrentUser()->getId());
		if (
			!$userPermissions->isAdminForEntity($entityTypeId)
			&& !$userPermissions->isCrmAdmin()
			&& !$userPermissions->entityType()->canReadItems($entityTypeId)
			&& !$userPermissions->configuration()->canManageDynamicTypes(
				ConfigurationCallSite::DynamicTypePermissions,
				ConfigurationScope::ofEntityType($entityTypeId),
			)
		)
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}

		$type = Container::getInstance()->getTypeByEntityTypeId($entityTypeId);
		if (!$type)
		{
			$this->addError(new Error(Loc::getMessage('CRM_TYPE_TYPE_NOT_FOUND')));

			return null;
		}

		return [
			'type' => $type->jsonSerialize(),
		];
	}

	public function listAction(array $order = null, array $filter = null, PageNavigation $pageNavigation = null): ?Page
	{
		$parameters = [];

		$parameters['filter'] = $this->removeDotsFromKeys($this->convertKeysToUpper((array)$filter));

		$userPermissions = Container::getInstance()->getUserPermissions($this->getCurrentUser()->getId());
		$automatedSolutionId = $this->singleAutomatedSolutionOfFilter($parameters['filter']);
		$hasPermissions = $userPermissions->configuration()->canManageDynamicTypes(
			ConfigurationCallSite::TypeControllerRead,
			ConfigurationScope::ofDynamicTypeTarget($automatedSolutionId),
		);
		if (!$hasPermissions)
		{
			$this->addError(ErrorCode::getAccessDeniedError());
			return null;
		}

		$typeTable = Container::getInstance()->getDynamicTypeDataClass();

		// the additional workplaces are not a column of the type table
		$allowedFields = array_values(
			array_diff(array_keys($typeTable::getFieldsInfo()), ['ADDITIONAL_CUSTOM_SECTION_IDS']),
		);

		if (!$this->validateFilter($parameters['filter'], $allowedFields))
		{
			return null;
		}

		$scopeFilter = ['=CUSTOM_SECTION_ID' => $automatedSolutionId];
		if ($automatedSolutionId === null)
		{
			$allowedSolutionIds = [0];
			$automatedSolutions = Container::getInstance()->getAutomatedSolutionManager()->getAutomatedSolutionsForPermissions();
			$userPermissions->configuration()->preloadPermissions(array_map(
				static fn(array $solution): ConfigurationScope =>
					ConfigurationScope::ofDynamicTypeTarget((int)$solution['ID']),
				$automatedSolutions,
			));
			foreach ($automatedSolutions as $solution)
			{
				if ($userPermissions->configuration()->canManageDynamicTypes(
					ConfigurationCallSite::TypeControllerRead,
					ConfigurationScope::ofDynamicTypeTarget((int)$solution['ID']),
				))
				{
					$allowedSolutionIds[] = (int)$solution['ID'];
				}
			}
			$scopeFilter = [
				'LOGIC' => 'OR',
				'=CUSTOM_SECTION_ID' => null,
				'@CUSTOM_SECTION_ID' => $allowedSolutionIds,
			];
		}
		$parameters['filter'] = [
			$parameters['filter'],
			$scopeFilter,
			'!@ENTITY_TYPE_ID' => \CCrmOwnerType::getDynamicTypeBasedStaticEntityTypeIds(),
		];

		if(is_array($order))
		{
			$parameters['order'] = $this->convertKeysToUpper($order);
			$parameters['order'] = $this->convertValuesToUpper(
				$parameters['order'],
				Converter::TO_UPPER | Converter::VALUES,
			);
			if (!$this->validateOrder($parameters['order'], $allowedFields))
			{
				return null;
			}
		}

		if($pageNavigation)
		{
			$parameters['offset'] = $pageNavigation->getOffset();
			$parameters['limit'] = $pageNavigation->getLimit();
		}

		$types = [];

		$list = $typeTable::getList($parameters);
		while($type = $list->fetchObject())
		{
			$types[] = $type->jsonSerialize(false);
		}

		return new Page('types', $types, static function() use ($parameters, $typeTable)
		{
			return $typeTable::getCount($parameters['filter'] ?? []);
		});
	}

	/**
	 * The workplace a normalised filter narrows the list down to, and `null` - the CRM contour - for a
	 * list that names no single one.
	 *
	 * Only the plain key with a scalar positive identifier narrows the answer to one contour. An
	 * operator prefix keeps a key of its own (`=CUSTOM_SECTION_ID`), an array of identifiers names
	 * several workplaces, and a disjunction of the whole filter leaves rows of every contour in the
	 * answer - so each of those is asked of CRM, which is the contour this action used to ask about as a
	 * whole.
	 */
	private function singleAutomatedSolutionOfFilter(array $filter): ?int
	{
		if (isset($filter['LOGIC']))
		{
			return null;
		}

		$customSectionId = $filter['CUSTOM_SECTION_ID'] ?? null;
		if (!is_int($customSectionId) && !is_string($customSectionId))
		{
			return null;
		}

		$automatedSolutionId = (int)$customSectionId;

		return $automatedSolutionId > 0 ? $automatedSolutionId : null;
	}

	public function addAction(array $fields, ?\CRestServer $server = null): ?array
	{
		$builder = (new Integration\Analytics\Builder\Automation\Type\CreateEvent())
			->setSection(Integration\Analytics\Dictionary::SECTION_REST)
		;

		if ($this->isRest())
		{
			$builder->setSource(Integration\Analytics\Dictionary::getApplicationSource($server?->getClientId()));

			$builder
				->setStatus(Integration\Analytics\Dictionary::STATUS_ATTEMPT)
				->buildEvent()
				->send()
			;
		}

		$result = $this->add($fields);

		if ($this->isRest())
		{
			if (isset($result['type']['id']))
			{
				$builder->setId($result['type']['id']);
			}

			if ($this->getErrors())
			{
				$builder->setStatus(Integration\Analytics\Dictionary::STATUS_ERROR);
			}
			else
			{
				$builder->setStatus(Integration\Analytics\Dictionary::STATUS_SUCCESS);
			}

			$builder
				->buildEvent()
				->send()
			;
		}

		return $result;
	}

	private function add(array $fields): ?array
	{
		$originalFields = $fields;
		$fields = $this->normalizeFields($fields);

		$dataClass = Container::getInstance()->getDynamicTypeDataClass();
		$fields = $this->prepareCustomSectionsSnapshot($fields);
		if ($fields === null)
		{
			return null;
		}
		$fields = $this->prepareAdditionalCustomSections($dataClass::createObject(), $fields);
		if ($fields === null)
		{
			return null;
		}

		$entityTypeId = $fields['ENTITY_TYPE_ID'] ?? 0;
		$userPermissions = Container::getInstance()->getUserPermissions($this->getCurrentUser()->getId());
		$automatedSolutionId = $this->resolveAutomatedSolutionId($fields);
		if ($automatedSolutionId === null)
		{
			return null;
		}
		$hasPermissions = $userPermissions->configuration()->canManageDynamicTypes(
			ConfigurationCallSite::TypeControllerAdd,
			ConfigurationScope::ofDynamicTypeTarget($automatedSolutionId),
		);
		if (!$hasPermissions)
		{
			$this->addError(ErrorCode::getAccessDeniedError());
			return null;
		}
		$fields['NAME'] = $dataClass::generateName($fields['TITLE']);
		if (
			!empty($entityTypeId)
			&& in_array((int)$entityTypeId, \CCrmOwnerType::getDynamicTypeBasedStaticEntityTypeIds(), true)
		)
		{
			$this->addError(new Error('entityTypeId is out of allowed range', ErrorCode::INVALID_ARG_VALUE));

			return null;
		}

		$type = $dataClass::createObject();

		return $this->update($type, $fields, $originalFields);
	}

	public function updateAction(?Dynamic\Type $type = null, array $fields = []): ?array
	{
		$builder = (new Integration\Analytics\Builder\Automation\Type\EditEvent())
			->setSection(Integration\Analytics\Dictionary::SECTION_REST)
		;
		if ($type)
		{
			$builder->setId($type->getId());
		}

		if ($this->isRest())
		{
			$builder
				->setStatus(Integration\Analytics\Dictionary::STATUS_ATTEMPT)
				->buildEvent()
				->send()
			;
		}

		$result = $this->update($type, $fields);

		if ($this->isRest())
		{
			if ($this->getErrors())
			{
				$builder->setStatus(Integration\Analytics\Dictionary::STATUS_ERROR);
			}
			else
			{
				$builder->setStatus(Integration\Analytics\Dictionary::STATUS_SUCCESS);
			}

			$builder
				->buildEvent()
				->send()
			;
		}

		return $result;
	}

	private function update(
		?Dynamic\Type $type = null,
		array $fields = [],
		?array $originalFields = null,
	): ?array
	{
		if($type === null)
		{
			return null;
		}
		if ($originalFields === null)
		{
			$originalFields = $fields;
			$fields = $this->normalizeFields($fields);
			$fields = $this->prepareCustomSectionsSnapshot($fields);
			if ($fields === null)
			{
				return null;
			}
			$fields = $this->prepareAdditionalCustomSections($type, $fields);
			if ($fields === null)
			{
				return null;
			}
		}

		$isNew = ($type->getId() <= 0);

		$userPermissions = Container::getInstance()->getUserPermissions($this->getCurrentUser()->getId());
		$automatedSolutionId = $this->resolveAutomatedSolutionId($fields);
		if ($automatedSolutionId === null)
		{
			return null;
		}
		if ($isNew)
		{
			$hasPermissions = $userPermissions->configuration()->canManageDynamicTypes(
				ConfigurationCallSite::TypeControllerUpdate,
				ConfigurationScope::ofDynamicTypeTarget($automatedSolutionId),
			);
		}
		else
		{
			$hasPermissions = $userPermissions->configuration()->canManageDynamicTypes(
				ConfigurationCallSite::TypeControllerUpdate,
				ConfigurationScope::ofEntityType($type->getEntityTypeId()),
			);
		}

		$currentCustomSectionId = $type->getCustomSectionId();
		if ($currentCustomSectionId > 0)
		{
			$currentAutomatedSolution = Container::getInstance()->getAutomatedSolutionManager()->getAutomatedSolution($currentCustomSectionId);
			if (
				(int)($currentAutomatedSolution['INTRANET_CUSTOM_SECTION_ID'] !== (int)($fields['CUSTOM_SECTION_ID'] ?? 0))
				&& AutomatedSolutionTable::isImportedFromMarketplace($currentAutomatedSolution['SOURCE_ID'] ?? 0)
			)
			{
				$errorText = Loc::getMessage('CRM_CONTROLLER_TYPE_CHANGE_CUSTOM_SECTION_IN_IMPORTED_AUTOMATED_SOLUTION_ERROR');
				$this->addError(new Error($errorText));

				return null;
			}
		}

		if (!$hasPermissions)
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}
		if (
			array_key_exists('CUSTOM_SECTIONS', $fields)
			&& !$userPermissions->automatedSolution()->canEdit()
		)
		{
			if ($this->isCustomSectionsChangeRequested($fields))
			{
				$this->addError(ErrorCode::getAccessDeniedError());

				return null;
			}

			unset($fields['CUSTOM_SECTIONS'], $fields['CUSTOM_SECTIONS_SNAPSHOT']);
		}
		if (
			array_key_exists('ADDITIONAL_CUSTOM_SECTION_IDS', $fields)
			&& $this->isAdditionalCustomSectionsChanged($type, $fields)
			&& !$this->canEditChangedAdditionalCustomSections($type, $fields, $userPermissions)
		)
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}

		$fieldKeysToUnset = ['ID', 'IS_EXTERNAL', 'CREATED_TIME', 'CREATED_BY', 'UPDATED_TIME', 'UPDATED_BY'];
		$fieldKeysToNotSetToType = ['CUSTOM_SECTION_ID'];

		$restriction = RestrictionManager::getDynamicTypesLimitRestriction();
		if ($isNew && $restriction->isCreateTypeRestricted())
		{
			$this->addError($restriction->getCreateTypeRestrictedError());
			return null;
		}

		if (!$isNew && $restriction->isTypeSettingsRestricted($type->getEntityTypeId()))
		{
			$this->addError($restriction->getUpdateTypeRestrictedError());
			return null;
		}

		// Changing the contour of an existing type needs the right of both ends of the move, in either
		// direction. The right of the source contour is asked above, of the type itself; this is the right
		// of the contour the type is moved to, CRM included. A request that names no target contour at all
		// moves nothing - that is the key the binding itself is rebound by ({@see saveCustomSections()}).
		if (
			!$isNew
			&& array_key_exists('CUSTOM_SECTION_ID', $fields)
			&& (int)$type->getCustomSectionId() !== (int)$automatedSolutionId
			&& !$userPermissions->configuration()->canManageDynamicTypes(
				ConfigurationCallSite::TypeControllerUpdate,
				ConfigurationScope::ofDynamicTypeTarget($automatedSolutionId),
			)
		)
		{
			$this->addError(ErrorCode::getAccessDeniedError());
			return null;
		}

		$isExternal = isset($fields['IS_EXTERNAL']) && $fields['IS_EXTERNAL'] === 'true';
		$isCustomSectionSelected = isset($fields['CUSTOM_SECTION_ID']) && $fields['CUSTOM_SECTION_ID'] !== '0';
		if ($isExternal && $isNew && !$isCustomSectionSelected)
		{
			$this->addError(
				new Error(Loc::getMessage('CRM_CONTROLLER_TYPE_EXTERNAL_TYPE_WITHOUT_CUSTOM_SECTION_ERROR')),
			);

			return null;
		}

		if (isset($fields['TITLE']))
		{
			$fields['TITLE'] = trim($fields['TITLE']);
		}

		if (array_key_exists('DESCRIPTION', $fields))
		{
			if ($this->isRest())
			{
				unset($fields['DESCRIPTION']);
			}
			else
			{
				$descriptionResult = (new DescriptionNormalizer())->normalize($fields['DESCRIPTION']);
				if (!$descriptionResult->isSuccess())
				{
					$this->addErrors($descriptionResult->getErrors());

					return null;
				}

				$fields['DESCRIPTION'] = $descriptionResult->getData()['description'];
			}
		}

		if (!$isNew)
		{
			$fieldKeysToUnset = array_merge(['ENTITY_TYPE_ID', 'NAME'], $fieldKeysToUnset);
		}

		foreach ($fieldKeysToUnset as $fieldKeyToUnset)
		{
			if (isset($fields[$fieldKeyToUnset]))
			{
				unset($fields[$fieldKeyToUnset]);
			}
		}

		$fields = $this->prepareStartCatalogFields($type, $fields, $isNew);
		if ($fields === null)
		{
			return null;
		}

		if (!$this->isStartCatalogFormBindingValid($type, $fields, $isNew))
		{
			return null;
		}

		// the browser cannot send null, so an emptied choice comes as 0 or an empty string
		if (array_key_exists('START_CATALOG_FORM_ID', $fields) && (int)$fields['START_CATALOG_FORM_ID'] <= 0)
		{
			$fields['START_CATALOG_FORM_ID'] = null;
		}

		if ($this->isRest())
		{
			unset($fields[Address::FIELD_PAGE_CODE]);
		}

		// the address is checked and locked before the type and its workplaces are saved
		$addressResult = $this->lockAddress($type, $fields);
		if (!$addressResult->isSuccess())
		{
			$this->addErrors($addressResult->getErrors());

			return null;
		}

		/** @var Address|null $addressOwner */
		$addressOwner = $addressResult->getData()['owner'] ?? null;
		try
		{
			$result = $this->saveType($type, $fields, $originalFields, $fieldKeysToNotSetToType);
		}
		finally
		{
			$releaseResult = $addressOwner?->release();
		}

		if ($releaseResult !== null && ($releaseResult->getData()['hasPostponedSteps'] ?? false))
		{
			$this->addErrors($releaseResult->getErrors());
			if (is_array($result))
			{
				// the workplaces deleted after the release are not in the response yet
				$result['type'] = $this->getAction($type)['type'] ?? $result['type'];
			}
		}

		return $result;
	}

	private function saveType(
		Dynamic\Type $type,
		array $fields,
		array $originalFields,
		array $fieldKeysToNotSetToType,
	): ?array
	{
		foreach($fields as $name => $value)
		{
			if($type->entity->hasField($name) && !in_array($name, $fieldKeysToNotSetToType, true))
			{
				$type->set($name, $value);
			}
		}

		$isTitleChanged = $type->isChanged('TITLE');
		$pageCodeBefore = $type->isNew()
			? null
			: Integration\IntranetManager::getCustomSectionPageAddress($type->getEntityTypeId())['code']
		;

		$result = $type->save();
		if($result->isSuccess())
		{
			$this->saveConversionMap($type->getEntityTypeId(), $fields);
			if ($type->getIsUseInUserfieldEnabled())
			{
				$this->saveLinkedUserFields(\CCrmOwnerType::ResolveName($type->getEntityTypeId()), $originalFields);
			}
			$relationsResult = $this->saveRelations($type->getEntityTypeId(), $fields);
			if (!$relationsResult->isSuccess())
			{
				$this->addErrors($relationsResult->getErrors());
			}

			$typeFromContainer = Container::getInstance()->getDynamicTypesMap()->getTypesCollection()->getByPrimary($type->getId());  // to avoid inconsistent with data from \Bitrix\Crm\Service\Container::getTypeByEntityTypeId
			$customSectionsResult = $this->saveCustomSections($typeFromContainer, $fields, $isTitleChanged);
			if (!$customSectionsResult->isSuccess())
			{
				$this->addErrors($customSectionsResult->getErrors());
			}
			elseif (array_key_exists('ADDITIONAL_CUSTOM_SECTION_IDS', $fields))
			{
				$additionalResult = $this->saveAdditionalCustomSections(
					$typeFromContainer,
					$fields['ADDITIONAL_CUSTOM_SECTION_IDS'],
					$customSectionsResult->getData()['newCustomSectionIdsMap'] ?? [],
				);
				if (!$additionalResult->isSuccess())
				{
					$this->addErrors($additionalResult->getErrors());
				}
			}
			$type->setCustomSectionId($typeFromContainer->getCustomSectionId());
			Container::getInstance()->getTypeByEntityTypeId($type->getEntityTypeId())?->setCustomSectionId($typeFromContainer->getCustomSectionId()); // update cached object

			$result = $this->getAction($type);
			if (is_array($result) && ($this->getScope() === static::SCOPE_AJAX))
			{
				$pageAddress = Integration\IntranetManager::getCustomSectionPageAddress($type->getEntityTypeId());
				$result['urlTemplates'] = Container::getInstance()->getRouter()->getTemplatesForJsRouter();
				$result['isUrlChanged'] = ($customSectionsResult->getData()['isCustomSectionChanged'] ?? false)
					|| $pageAddress['code'] !== $pageCodeBefore
				;
				$result['description'] = $type->getDescription();
				$result['pageCode'] = $pageAddress['code'];
				$result['pageUrl'] = $pageAddress['url'];
				$result['isAddressEditingSupported'] = Address::isEditingSupported();
			}

			return $result;
		}

		$this->addErrors($result->getErrors());
		return null;
	}

	/**
	 * Takes the address lock if the save writes an address: the explicit one, the generated one of a moved page or
	 * of a new workplace, and checks the explicit address of the type page under it. The lock is taken before the type
	 * is saved, so a busy address writes nothing.
	 *
	 * @return Result data 'owner' is the Address that holds the lock, if any
	 */
	private function lockAddress(Dynamic\Type $type, array $fields): Result
	{
		$targetCustomSectionId = array_key_exists('CUSTOM_SECTION_ID', $fields)
			? $fields['CUSTOM_SECTION_ID']
			: $this->getPrimaryCustomSectionId($type)
		;
		$isNewTarget = is_string($targetCustomSectionId) && str_starts_with($targetCustomSectionId, 'new');
		$targetIntranetId = !$isNewTarget && is_scalar($targetCustomSectionId) ? (int)$targetCustomSectionId : 0;

		$isPageCodeProvided = Address::isProvided($fields, Address::FIELD_PAGE_CODE);
		if ($isPageCodeProvided && !$isNewTarget && $targetIntranetId <= 0)
		{
			return Address::createPageWithoutSectionResult();
		}

		$isMove = $isNewTarget
			|| ($targetIntranetId > 0 && $targetIntranetId !== $this->getPrimaryCustomSectionId($type))
		;
		$isSectionAdded = $this->hasNewCustomSections($fields['CUSTOM_SECTIONS'] ?? null);
		if (!$isPageCodeProvided && !$isMove && !$isSectionAdded)
		{
			return new Result();
		}

		// sections and pages share one lock; the target determines the field of a busy-address error
		$owner = new Address();
		$acquireResult = $targetIntranetId > 0
			? $owner->acquire(Address::getPagesLockName($targetIntranetId), Address::FIELD_PAGE_CODE)
			: $owner->acquire(
				Address::getSectionsLockName(),
				$isPageCodeProvided ? Address::FIELD_PAGE_CODE : Address::FIELD_CODE,
			)
		;
		if (!$acquireResult->isSuccess())
		{
			return $acquireResult;
		}

		// the explicit code is checked under the lock, so another writer cannot take it before this save
		if ($isPageCodeProvided)
		{
			$validationResult = $isNewTarget
				? Address::validatePageOfNewSection($fields[Address::FIELD_PAGE_CODE])
				: Address::validatePage(
					$fields[Address::FIELD_PAGE_CODE],
					$targetIntranetId,
					$type->isNew() ? null : IntranetQueries::getPageByEntityTypeId($type->getEntityTypeId())?->getId(),
				)
			;
			if (!$validationResult->isSuccess())
			{
				$owner->release();

				return $validationResult;
			}
		}

		return (new Result())->setData(['owner' => $owner]);
	}

	private function hasNewCustomSections(mixed $providedCustomSections): bool
	{
		foreach (is_array($providedCustomSections) ? $providedCustomSections : [] as $customSection)
		{
			$id = is_array($customSection) ? ($customSection['ID'] ?? null) : null;
			if ($id === null || (is_string($id) && str_starts_with($id, 'new')))
			{
				return true;
			}
		}

		return false;
	}

	private function prepareStartCatalogFields(Dynamic\Type $type, array $fields, bool $isNew): ?array
	{
		if (Feature::enabled(SmartProcessStartForms::class))
		{
			return $fields;
		}

		foreach (['IS_START_CATALOG_ENABLED', 'START_CATALOG_FORM_ID', 'IS_CREATE_BY_FORM_ENABLED'] as $name)
		{
			if (!array_key_exists($name, $fields))
			{
				continue;
			}

			$field = $type->entity->getField($name);
			$currentValue = $isNew ? $field->getDefaultValue() : $type->get($name);
			$value = $this->normalizeStartCatalogFieldValue($name, $fields[$name]);
			if ($value === null || $value !== $this->normalizeStartCatalogFieldValue($name, $currentValue))
			{
				$this->addError(ErrorCode::getAccessDeniedError());

				return null;
			}

			unset($fields[$name]);
		}

		return $fields;
	}

	private function normalizeStartCatalogFieldValue(string $name, mixed $value): int|bool|null
	{
		if ($name !== 'START_CATALOG_FORM_ID')
		{
			if (!in_array($value, [true, false, 1, 0, 'Y', 'N', '1', '0', 'true', 'false'], true))
			{
				return null;
			}

			return in_array($value, [true, 1, 'Y', '1', 'true'], true);
		}

		if ($value === null || $value === '')
		{
			return 0;
		}

		if (is_int($value))
		{
			return $value >= 0 ? $value : null;
		}

		if (
			is_string($value)
			&& preg_match('/^[0-9]+$/D', $value) === 1
			&& (string)(int)$value === (ltrim($value, '0') ?: '0')
		)
		{
			return (int)$value;
		}

		return null;
	}

	/**
	 * Only a living form of this smart process may be chosen; a new smart process has none yet.
	 * An unchanged binding is kept even if the form has become unavailable since.
	 */
	private function isStartCatalogFormBindingValid(Dynamic\Type $type, array $fields, bool $isNew): bool
	{
		if (!array_key_exists('START_CATALOG_FORM_ID', $fields))
		{
			return true;
		}

		$formId = (int)$fields['START_CATALOG_FORM_ID'];
		if ($formId <= 0 || (!$isNew && $formId === (int)$type->getStartCatalogFormId()))
		{
			return true;
		}

		if (!$isNew)
		{
			$entityTypeId = (int)$type->getEntityTypeId();
			$liveForms = (new FormResolver())->getLiveForms([$entityTypeId])[$entityTypeId] ?? [];
			$liveFormIds = array_column($liveForms, 'id');
			if (in_array($formId, $liveFormIds, true))
			{
				return true;
			}
		}

		$this->addError(
			new Error(
				Loc::getMessage('CRM_CONTROLLER_TYPE_START_CATALOG_UNSUITABLE_FORM_ERROR'),
				ErrorCode::INVALID_ARG_VALUE,
			),
		);

		return false;
	}

	private function normalizeFields(array $fields): array
	{
		if (array_key_exists('CUSTOM_SECTION_ID', $fields))
		{
			$fields['customSectionId'] = $fields['CUSTOM_SECTION_ID'];
			unset($fields['CUSTOM_SECTION_ID']);
		}

		return $this->convertKeysToUpper($fields);
	}

	private function resolveAutomatedSolutionId(array $fields): ?int
	{
		$customSectionId = (int)($fields['CUSTOM_SECTION_ID'] ?? 0);
		if ($customSectionId <= 0)
		{
			return $customSectionId;
		}

		$automatedSolutionId = AutomatedSolutionTable::query()
			->setSelect(['ID'])
			->where('INTRANET_CUSTOM_SECTION_ID', $customSectionId)
			->fetchObject()
			?->getId()
		;
		if ($automatedSolutionId === null)
		{
			$this->addError(new Error('customSectionId is invalid', ErrorCode::INVALID_ARG_VALUE));
		}

		return $automatedSolutionId;
	}

	/**
	 * Validates the provided additional workplaces and applies the rule of the primary one: without a primary
	 * workplace the first of the resulting additional ones - the provided ones or, if not provided, the current
	 * ones - becomes primary. So the promotion is checked and done as an explicit move of the type.
	 */
	private function prepareAdditionalCustomSections(Dynamic\Type $type, array $fields): ?array
	{
		if (array_key_exists('ADDITIONAL_CUSTOM_SECTION_IDS', $fields))
		{
			$additionalIds = $this->normalizeAdditionalCustomSectionIds(
				$fields['ADDITIONAL_CUSTOM_SECTION_IDS'],
				$fields['CUSTOM_SECTIONS'] ?? null,
				$fields['CUSTOM_SECTIONS_SNAPSHOT'] ?? null,
			);
			if ($additionalIds === null)
			{
				return null;
			}

			$fields['ADDITIONAL_CUSTOM_SECTION_IDS'] = $additionalIds;
		}
		else
		{
			$additionalIds = $this->getAdditionalCustomSectionIds($type);
		}

		$primaryId = array_key_exists('CUSTOM_SECTION_ID', $fields)
			? $fields['CUSTOM_SECTION_ID']
			: $this->getPrimaryCustomSectionId($type)
		;
		if (!empty($additionalIds) && $this->isEmptyCustomSectionId($primaryId))
		{
			$promotedId = $additionalIds[0];
			// the right to manage the types of the target workplace is checked as for any move of the type
			if (is_int($promotedId) && $this->isAutomatedSolutionOfCustomSectionLocked($promotedId))
			{
				$this->addError(ErrorCode::getAccessDeniedError());

				return null;
			}

			$fields['CUSTOM_SECTION_ID'] = $promotedId;
		}

		return $fields;
	}

	/**
	 * @return Array<int|string>|null unique intranet custom section ids in their order; ids of the sections added
	 * by the same request stay as they are ('new...'). An id of a workplace of the snapshot that is deleted
	 * after the form was opened is dropped. Null if any id is invalid.
	 *
	 * @param array<array{ID: int, TITLE: string}>|null $snapshot normalized snapshot of the form, if provided
	 */
	private function normalizeAdditionalCustomSectionIds(
		mixed $value,
		mixed $providedCustomSections,
		?array $snapshot,
	): ?array
	{
		if ($value === null || $value === '')
		{
			return [];
		}

		if (!is_array($value))
		{
			$this->addError(new Error('additionalCustomSectionIds should be an array', ErrorCode::INVALID_ARG_VALUE));

			return null;
		}

		$newIds = [];
		foreach ((is_array($providedCustomSections) ? $providedCustomSections : []) as $customSection)
		{
			$id = is_array($customSection) ? ($customSection['ID'] ?? null) : null;
			if (is_string($id) && str_starts_with($id, 'new'))
			{
				$newIds[] = $id;
			}
		}

		$snapshotIds = array_column($snapshot ?? [], 'ID');

		$manager = Container::getInstance()->getAutomatedSolutionManager();
		$result = [];
		foreach ($value as $id)
		{
			if (is_string($id) && str_starts_with($id, 'new'))
			{
				$isKnown = in_array($id, $newIds, true);
			}
			elseif (is_int($id) || (is_string($id) && preg_match('/^[0-9]+$/D', $id) === 1))
			{
				$isKnown = $manager->getAutomatedSolutionByIntranetCustomSectionId((int)$id) !== null;
				$id = (int)$id;
				if (!$isKnown && in_array($id, $snapshotIds, true))
				{
					continue;
				}
			}
			else
			{
				$isKnown = false;
			}

			if (!$isKnown)
			{
				$this->addError($this->getUnknownAdditionalCustomSectionError($id));

				return null;
			}

			if (!in_array($id, $result, true))
			{
				$result[] = $id;
			}
		}

		return $result;
	}

	private function isEmptyCustomSectionId(mixed $customSectionId): bool
	{
		if (is_string($customSectionId) && str_starts_with($customSectionId, 'new'))
		{
			return false;
		}

		return is_scalar($customSectionId) ? (int)$customSectionId <= 0 : $customSectionId === null;
	}

	private function isAdditionalCustomSectionsChanged(Dynamic\Type $type, array $fields): bool
	{
		$providedIds = $this->getProvidedAdditionalCustomSectionIds($type, $fields);

		return $providedIds !== $this->getAdditionalCustomSectionIds($type);
	}

	/**
	 * @return Array<int|string> the provided additional workplaces without the primary one
	 */
	private function getProvidedAdditionalCustomSectionIds(Dynamic\Type $type, array $fields): array
	{
		$primaryId = array_key_exists('CUSTOM_SECTION_ID', $fields)
			? $fields['CUSTOM_SECTION_ID']
			: $this->getPrimaryCustomSectionId($type)
		;
		$primaryId = is_scalar($primaryId) ? (string)$primaryId : '';

		// the primary workplace is dropped from the additional ones on save, so it is not a change of them
		return array_values(array_filter(
			$fields['ADDITIONAL_CUSTOM_SECTION_IDS'],
			static fn(int|string $id): bool => (string)$id !== $primaryId,
		));
	}

	/**
	 * Besides the right to edit automated solutions, every existing workplace the type is added to or removed
	 * from must be editable itself: a locked one is not.
	 */
	private function canEditChangedAdditionalCustomSections(
		Dynamic\Type $type,
		array $fields,
		UserPermissions $userPermissions,
	): bool
	{
		if (!$userPermissions->automatedSolution()->canEdit())
		{
			return false;
		}

		$providedIds = $this->getProvidedAdditionalCustomSectionIds($type, $fields);
		$currentIds = $this->getAdditionalCustomSectionIds($type);
		$changedIds = [...array_diff($providedIds, $currentIds), ...array_diff($currentIds, $providedIds)];
		foreach ($changedIds as $customSectionId)
		{
			if (
				is_int($customSectionId)
				&& !$this->canEditAutomatedSolutionOfCustomSection($userPermissions, $customSectionId)
			)
			{
				return false;
			}
		}

		return true;
	}

	private function canEditAutomatedSolutionOfCustomSection(
		UserPermissions $userPermissions,
		int $intranetCustomSectionId,
	): bool
	{
		$automatedSolution = Container::getInstance()
			->getAutomatedSolutionManager()
			->getAutomatedSolutionByIntranetCustomSectionId($intranetCustomSectionId)
		;
		$automatedSolutionId = isset($automatedSolution['ID']) ? (int)$automatedSolution['ID'] : null;

		return $userPermissions->automatedSolution()->canEdit($automatedSolutionId);
	}

	private function isAutomatedSolutionOfCustomSectionLocked(int $intranetCustomSectionId): bool
	{
		$automatedSolution = Container::getInstance()
			->getAutomatedSolutionManager()
			->getAutomatedSolutionByIntranetCustomSectionId($intranetCustomSectionId)
		;

		return
			isset($automatedSolution['ID'])
			&& CapabilityAccessChecker::getInstance()->isLockedAutomatedSolution((int)$automatedSolution['ID'])
		;
	}

	private function saveAdditionalCustomSections(
		Dynamic\Type $type,
		array $customSectionIds,
		array $newCustomSectionIdsMap,
	): Result
	{
		$manager = Container::getInstance()->getAutomatedSolutionManager();

		$automatedSolutionIds = [];
		foreach ($customSectionIds as $customSectionId)
		{
			$intranetCustomSectionId = is_string($customSectionId)
				? (int)($newCustomSectionIdsMap[$customSectionId] ?? 0)
				: $customSectionId
			;
			$automatedSolution = $manager->getAutomatedSolutionByIntranetCustomSectionId($intranetCustomSectionId);
			if (!$automatedSolution)
			{
				return (new Result())->addError($this->getUnknownAdditionalCustomSectionError($customSectionId));
			}

			$automatedSolutionIds[] = (int)$automatedSolution['ID'];
		}

		return $manager->setTypeAdditionalAutomatedSolutions($type, $automatedSolutionIds);
	}

	/**
	 * @return int[] intranet custom section ids of the additional workplaces of the type, in their order
	 */
	private function getAdditionalCustomSectionIds(Dynamic\Type $type): array
	{
		if ($type->getId() <= 0)
		{
			return [];
		}

		$manager = Container::getInstance()->getAutomatedSolutionManager();

		$result = [];
		foreach ($manager->getAdditionalAutomatedSolutionIds($type->getId()) as $automatedSolutionId)
		{
			$automatedSolution = $manager->getAutomatedSolution($automatedSolutionId);
			$customSectionId = (int)($automatedSolution['INTRANET_CUSTOM_SECTION_ID'] ?? 0);
			if ($customSectionId > 0)
			{
				$result[] = $customSectionId;
			}
		}

		return $result;
	}

	private function getPrimaryCustomSectionId(Dynamic\Type $type): int
	{
		$automatedSolutionId = (int)$type->getCustomSectionId();
		if ($automatedSolutionId <= 0)
		{
			return 0;
		}

		$automatedSolution = Container::getInstance()->getAutomatedSolutionManager()->getAutomatedSolution(
			$automatedSolutionId,
		);

		return (int)($automatedSolution['INTRANET_CUSTOM_SECTION_ID'] ?? 0);
	}

	private function getUnknownAdditionalCustomSectionError(mixed $customSectionId): Error
	{
		$id = is_scalar($customSectionId) ? (string)$customSectionId : gettype($customSectionId);

		return new Error(
			"additionalCustomSectionIds: custom section '{$id}' is not found",
			ErrorCode::INVALID_ARG_VALUE,
		);
	}

	public function deleteAction(?Dynamic\Type $type = null): ?array
	{
		$builder = (new Integration\Analytics\Builder\Automation\Type\DeleteEvent())
			->setSection(Integration\Analytics\Dictionary::SECTION_REST)
		;
		if ($type)
		{
			$builder->setId($type->getId());
		}

		if ($this->isRest())
		{
			$builder
				->setStatus(Integration\Analytics\Dictionary::STATUS_ATTEMPT)
				->buildEvent()
				->send()
			;
		}

		$result = $this->delete($type);

		if ($this->isRest())
		{
			if ($this->getErrors())
			{
				$builder->setStatus(Integration\Analytics\Dictionary::STATUS_ERROR);
			}
			else
			{
				$builder->setStatus(Integration\Analytics\Dictionary::STATUS_SUCCESS);
			}

			$builder
				->buildEvent()
				->send()
			;
		}

		return $result;
	}

	private function delete(?Dynamic\Type $type = null): ?array
	{
		if($type === null)
		{
			return null;
		}
		$userPermissions = Container::getInstance()->getUserPermissions($this->getCurrentUser()->getId());
		$hasPermissions = $userPermissions->configuration()->canManageDynamicTypes(
			ConfigurationCallSite::TypeControllerDelete,
			ConfigurationScope::ofEntityType($type->getEntityTypeId()),
		);
		if (!$hasPermissions)
		{
			$this->addError(ErrorCode::getAccessDeniedError());
			return null;
		}

		$customSection = Integration\IntranetManager::getCustomSectionByEntityTypeId($type->getEntityTypeId());

		$deleteResult = $type->delete();
		if(!$deleteResult->isSuccess())
		{
			$this->addErrors($deleteResult->getErrors());
			return null;
		}

		$result = [];
		if ($this->getScope() === static::SCOPE_AJAX)
		{
			$result['isUrlChanged'] = !is_null($customSection);
		}

		return $result;
	}

	protected function saveConversionMap(int $entityTypeId, array $fields): void
	{
		// $conversionMap = $fields['CONVERSION_MAP'] ?? null;
		// if (!is_array($conversionMap))
		// {
		// 	return;
		// }
		//
		// if (array_key_exists('sourceTypes', $conversionMap))
		// {
		// 	$sourceTypes = $this->normalizeTypes((array)$conversionMap['sourceTypes']);
		// 	\Bitrix\Crm\Conversion\ConversionManager::setSourceTypes($entityTypeId, $sourceTypes);
		// }
		//
		// if (array_key_exists('destinationTypes', $conversionMap))
		// {
		// 	$destinationTypes = $this->normalizeTypes((array)$conversionMap['destinationTypes']);
		// 	\Bitrix\Crm\Conversion\ConversionManager::setDestinationTypes($entityTypeId, $destinationTypes);
		// }
	}

	protected function saveLinkedUserFields(string $entityTypeName, array $fields): void
	{
		$settings = $fields['linkedUserFields'] ?? null;
		if (!is_array($settings))
		{
			return;
		}

		$userFieldsMap = UserFieldManager::getLinkedUserFieldsMap();

		foreach ($settings as $name => $isEnabled)
		{
			if (isset($userFieldsMap[$name]))
			{
				UserFieldManager::enableEntityInUserField(
					$userFieldsMap[$name],
					$entityTypeName,
					$isEnabled === 'true'
				);
			}
		}
	}

	protected function saveRelations(int $entityTypeId, array $fields): Result
	{
		$result = new Result();
		$relations = $fields['RELATIONS'] ?? null;
		if (!is_array($relations))
		{
			return $result;
		}
		$relationManager = Container::getInstance()->getRelationManager();
		if (array_key_exists('PARENT', $relations))
		{
			$availableForBindingEntityTypes = $relationManager->getAvailableForParentBindingEntityTypes($entityTypeId);
			$selectedParentTypes = $this->prepareRelationsData((array)$relations['PARENT']);

			$relationsCollection = $relationManager->getRelations($entityTypeId);
			foreach ($availableForBindingEntityTypes as $availableTypeId => $description)
			{
				$typeResult = $this->processRelation(
					$relationsCollection,
					new RelationIdentifier($availableTypeId, $entityTypeId),
					$selectedParentTypes[$availableTypeId] ?? null
				);
				if (!$typeResult->isSuccess())
				{
					$result->addErrors($typeResult->getErrors());
				}
			}
		}

		if (array_key_exists('CHILD', $relations))
		{
			$availableForBindingEntityTypes = $relationManager->getAvailableForChildBindingEntityTypes($entityTypeId);
			$selectedChildTypes = $this->prepareRelationsData((array)$relations['CHILD']);

			$relationsCollection = $relationManager->getRelations($entityTypeId);
			foreach ($availableForBindingEntityTypes as $availableTypeId => $description)
			{
				$typeResult = $this->processRelation(
					$relationsCollection,
					new RelationIdentifier($entityTypeId, $availableTypeId),
					$selectedChildTypes[$availableTypeId] ?? null
				);
				if (!$typeResult->isSuccess())
				{
					$result->addErrors($typeResult->getErrors());
				}
			}
		}

		return $result;
	}

	protected function prepareRelationsData(array $relations): array
	{
		$result = [];

		foreach ($relations as $relationData)
		{
			if (!isset($relationData['ENTITY_TYPE_ID']))
			{
				continue;
			}
			$entityTypeId = (int)$relationData['ENTITY_TYPE_ID'];
			if ($entityTypeId > 0)
			{
				$result[$entityTypeId] = [
					'entityTypeId' => $entityTypeId,
					'isChildrenListEnabled' => $relationData['IS_CHILDREN_LIST_ENABLED'] === 'true',
				];
			}
		}

		return $result;
	}

	/**
	 * Processes data about relation.
	 * If there is data
	 * - if relation exists - update it
	 * - if no relation - create it
	 * If there is not data
	 * - if relation exists - remove it
	 *
	 * @param Collection $relations
	 * @param RelationIdentifier $identifier
	 * @param array|null $relationData
	 *
	 * @return Result
	 */
	protected function processRelation(
		Relation\Collection $relations,
		RelationIdentifier $identifier,
		?array $relationData
	): Result
	{
		$relationManager = Container::getInstance()->getRelationManager();
		$relation = $relations->get($identifier);
		if ($relationData)
		{
			if ($relation)
			{
				if ($relation->isChildrenListEnabled() !== $relationData['isChildrenListEnabled'])
				{
					$relation->setChildrenListEnabled($relationData['isChildrenListEnabled']);
					return $relationManager->updateTypesBinding($relation);
				}
			}
			else
			{
				$settings = (new Relation\Settings())
					->setIsChildrenListEnabled($relationData['isChildrenListEnabled']);
				return $relationManager->bindTypes(
					new Relation(
						$identifier,
						$settings,
					)
				);
			}
		}
		elseif ($relation)
		{
			return $relationManager->unbindTypes($relation->getIdentifier());
		}

		return new Result();
	}

	/**
	 * The snapshot of the workplaces the form showed is input only: it is validated before any change and passed
	 * to the save of the custom sections.
	 */
	private function prepareCustomSectionsSnapshot(array $fields): ?array
	{
		if (!array_key_exists('CUSTOM_SECTIONS_SNAPSHOT', $fields))
		{
			return $fields;
		}

		$snapshot = CustomSectionsSnapshot::normalize($fields['CUSTOM_SECTIONS_SNAPSHOT']);
		if ($snapshot === null)
		{
			$this->addError(new Error('customSectionsSnapshot is invalid', ErrorCode::INVALID_ARG_VALUE));

			return null;
		}

		$fields['CUSTOM_SECTIONS_SNAPSHOT'] = $snapshot;

		return $fields;
	}

	private function isCustomSectionsChangeRequested(array $fields): bool
	{
		if (!array_key_exists('CUSTOM_SECTIONS_SNAPSHOT', $fields))
		{
			return $this->hasCustomSectionsChanges($fields['CUSTOM_SECTIONS']);
		}

		return
			is_array($fields['CUSTOM_SECTIONS'])
			&& Container::getInstance()->getAutomatedSolutionManager()->hasCustomSectionsSnapshotChanges(
				$fields['CUSTOM_SECTIONS'],
				$fields['CUSTOM_SECTIONS_SNAPSHOT'],
			)
		;
	}

	private function hasCustomSectionsChanges(mixed $providedCustomSections): bool
	{
		if (!is_array($providedCustomSections))
		{
			return false;
		}

		$manager = Container::getInstance()->getAutomatedSolutionManager();
		$automatedSolutions = $manager->getExistingAutomatedSolutions();
		$providedIds = [];
		foreach ($providedCustomSections as $providedCustomSection)
		{
			$id = $providedCustomSection['ID'] ?? null;
			if ($id === null || (is_string($id) && str_starts_with($id, 'new')))
			{
				return true;
			}

			$id = (int)$id;
			if ($id <= 0)
			{
				continue;
			}

			$providedIds[] = $id;
			$automatedSolution = $automatedSolutions[$id] ?? null;
			if (
				$automatedSolution !== null
				&& ($providedCustomSection['TITLE'] ?? null) !== $automatedSolution['TITLE']
			)
			{
				return true;
			}
		}

		foreach ($manager->getExistingIntranetCustomSections() as $customSection)
		{
			$id = $customSection->getId();
			if (isset($automatedSolutions[$id]) && !in_array($id, $providedIds, true))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Process custom sections.
	 * - delete existing sections that do not present in query
	 * - update existing sections
	 * - add new sections
	 * - if page exists and section is another - update record
	 * - if page exists and there is not sectionId - delete record
	 * - if page does not exist - add record.
	 */
	protected function saveCustomSections(Dynamic\Type $type, array $fields, bool $isTypeTitleChanged): Result
	{
		static $whitelist = [
			'CUSTOM_SECTION_ID' => true,
			'CUSTOM_SECTIONS' => true,
			'CUSTOM_SECTIONS_SNAPSHOT' => true,
			Address::FIELD_PAGE_CODE => true,
		];

		$whitelistedFields = array_intersect_key($fields, $whitelist);

		$whitelistedFields['IS_TYPE_TITLE_CHANGED'] = $isTypeTitleChanged;

		return Container::getInstance()->getAutomatedSolutionManager()->setAutomatedSolutions($type, $whitelistedFields);
	}
}
