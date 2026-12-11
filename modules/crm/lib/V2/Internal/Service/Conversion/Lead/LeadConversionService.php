<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Conversion\Lead;

use Bitrix\Crm\Conversion\EntityConversionException;
use Bitrix\Crm\Conversion\LeadConversionConfig;
use Bitrix\Crm\Item;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Restriction\RestrictionManager;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\Settings\LeadSettings;
use Bitrix\Crm\V2\Public\Entity\Category\CategoryError;
use Bitrix\Main\Application;

/**
 * Converts a lead with the legacy converter and leaves no silent partial result.
 *
 * Everything that can be checked without a write is checked before the first write; what the run has
 * created or linked before a failure stays and is reported, so a retry can link it instead of creating it again.
 *
 * @internal
 */
class LeadConversionService
{
	/**
	 * Stands in for the id of a client the run is about to create: required client fields of a deal
	 * are checked for presence only.
	 */
	private const CREATED_CLIENT_PLACEHOLDER_ID = PHP_INT_MAX;

	private const CONVERTED_STATUS_ID = 'CONVERTED';

	/** The fields an entity is checked with for the permissions to add it, besides the funnel of a deal. */
	private const PERMISSION_FIELDS = [
		\CCrmOwnerType::Deal => ['STAGE_ID', 'ASSIGNED_BY_ID', 'OPENED'],
		\CCrmOwnerType::Contact => ['ASSIGNED_BY_ID', 'OPENED'],
		\CCrmOwnerType::Company => ['ASSIGNED_BY_ID', 'OPENED'],
	];

	private readonly LegacyLeadConverterAdapter $adapter;

	public function __construct(?LegacyLeadConverterAdapter $adapter = null)
	{
		$this->adapter = $adapter ?? new LegacyLeadConverterAdapter();
	}

	/**
	 * @throws LeadConversionException
	 */
	public function convert(LeadConversionParams $params): LeadConversionResult
	{
		$connection = Application::getConnection();
		$lockName = "crm_lead_convert_{$params->leadId}";
		if (!$connection->lock($lockName, 0))
		{
			throw new LeadConversionException(LeadConversionException::CONVERSION_IN_PROGRESS);
		}

		try
		{
			return $this->convertLocked($params);
		}
		finally
		{
			$connection->unlock($lockName);
		}
	}

	private function convertLocked(LeadConversionParams $params): LeadConversionResult
	{
		$leadId = $params->leadId;
		$permissions = Container::getInstance()->getUserPermissions($params->userId);

		$this->checkLeadsAvailable();
		$statusId = $this->checkLeadAccess($permissions, $leadId);

		if ($this->adapter->isLeadConverted($leadId))
		{
			throw new LeadConversionException(
				LeadConversionException::LEAD_ALREADY_CONVERTED,
				entities: $this->filterReadable($permissions, $this->adapter->findConvertedEntities($leadId)),
			);
		}

		$lead = new ItemIdentifier(\CCrmOwnerType::Lead, $leadId);
		if (!$permissions->item()->canChangeStage($lead, $statusId, self::CONVERTED_STATUS_ID))
		{
			throw new LeadConversionException(LeadConversionException::LEAD_STATUS_ACCESS_DENIED);
		}

		$config = $this->adapter->buildConfig($params);
		$targets = $this->adapter->resolveTargetEntityTypeIds($config, $leadId);
		$this->checkTargetsSupported($params, $targets);

		$leadDealIds = in_array(\CCrmOwnerType::Deal, $targets, true) ? $this->adapter->findLeadDealIds($leadId) : [];
		$leadDealId = $this->getLinkableLeadDealId($permissions, $leadDealIds);
		$linkedIds = $params->getLinkedIds() + ($leadDealId > 0 ? [\CCrmOwnerType::Deal => $leadDealId] : []);

		$clientIds = $linkedIds + $this->getBoundClientIds($leadId, $targets);
		$newTargets = array_values(array_filter(
			$targets,
			static fn(int $entityTypeId): bool => ($clientIds[$entityTypeId] ?? 0) <= 0,
		));

		if (!empty($newTargets) && !$this->adapter->isAutocreationEnabled())
		{
			throw new LeadConversionException(LeadConversionException::AUTOCREATION_DISABLED);
		}

		$this->checkLinkedEntities($permissions, $params->getLinkedIds());
		$this->checkLinkedEntitiesNotReplaced(
			$permissions,
			$leadId,
			$params->getLinkedIds(),
			$this->findLeadDealConflict($permissions, $leadDealIds, $leadDealId),
		);
		$this->checkAddPermissions($permissions, $config, $newTargets);

		$targetFields = $this->mapNewTargets($params, $config, $newTargets);
		$this->checkTargetStages($config, $targetFields);
		$this->checkItemAddPermissions($permissions, $config, $params, $targetFields);

		$unsynced = $this->collectUnsyncedUserFields($newTargets);
		if (!empty($unsynced))
		{
			if ($params->userFieldsSync === UserFieldsSyncMode::Create && !$permissions->isCrmAdmin())
			{
				throw new LeadConversionException(LeadConversionException::USER_FIELDS_SYNC_ACCESS_DENIED);
			}
			if ($params->userFieldsSync === null)
			{
				throw new LeadConversionException(
					LeadConversionException::USER_FIELDS_NOT_SYNCHRONIZED,
					$this->unsyncedViolations($unsynced),
				);
			}
		}

		$leadViolations = $this->toViolations(\CCrmOwnerType::Lead, $this->adapter->checkLeadFinalFields($leadId));
		if (!empty($leadViolations))
		{
			throw new LeadConversionException(LeadConversionException::LEAD_REQUIRED_FIELDS, $leadViolations);
		}

		$leadClientIds = $this->adapter->getReturnCustomerClientIds($leadId);
		$fieldViolations = $this->checkTargetFields(
			$params,
			$targetFields,
			$targets,
			$clientIds,
			$leadClientIds,
			$unsynced,
		);
		if (!empty($fieldViolations))
		{
			throw new LeadConversionException(LeadConversionException::TARGET_FIELDS_INVALID, $fieldViolations);
		}

		// The first write: it stays when the run fails, a retry needs no decision on the fields again.
		foreach (array_keys($unsynced) as $entityTypeId)
		{
			$this->adapter->applyUserFieldsSync($entityTypeId, $params->userFieldsSync);
		}

		return $this->execute($params, $config, $linkedIds, $leadClientIds);
	}

	/**
	 * @throws LeadConversionException
	 */
	private function checkLeadsAvailable(): void
	{
		if (!RestrictionManager::getLeadsRestriction()->hasPermission())
		{
			throw new LeadConversionException(LeadConversionException::LEADS_UNAVAILABLE_ON_PLAN);
		}
		if (!LeadSettings::isEnabled())
		{
			throw new LeadConversionException(LeadConversionException::LEADS_DISABLED);
		}
	}

	/**
	 * @return string the current status of the lead
	 * @throws LeadConversionException
	 */
	private function checkLeadAccess(UserPermissions $permissions, int $leadId): string
	{
		$statusId = $this->adapter->getLeadStatusId($leadId);
		if ($statusId === null)
		{
			throw new LeadConversionException(LeadConversionException::NOT_FOUND);
		}

		$deniedAction = null;
		if (!$permissions->item()->canRead(\CCrmOwnerType::Lead, $leadId))
		{
			$deniedAction = 'read';
		}
		elseif (!$permissions->item()->canUpdate(\CCrmOwnerType::Lead, $leadId))
		{
			$deniedAction = 'update';
		}
		if ($deniedAction !== null)
		{
			throw new LeadConversionException(
				LeadConversionException::LEAD_ACCESS_DENIED,
				[new FieldViolation(\CCrmOwnerType::Lead, $deniedAction, $deniedAction, '')],
			);
		}

		return $statusId;
	}

	/**
	 * @param int[] $targets
	 * @return array<int, int> a contact or a company already bound to the lead, which the converter reuses
	 */
	private function getBoundClientIds(int $leadId, array $targets): array
	{
		$result = [];
		foreach ([\CCrmOwnerType::Contact, \CCrmOwnerType::Company] as $entityTypeId)
		{
			if (in_array($entityTypeId, $targets, true))
			{
				$result[$entityTypeId] = $this->adapter->getBoundChildId($leadId, $entityTypeId);
			}
		}

		return $result;
	}

	/**
	 * The converter skips a target the lead does not support, a lead of a returning customer supports only
	 * a deal: the call is refused instead of converting the lead into less than it asked for.
	 *
	 * @param int[] $targets
	 * @throws LeadConversionException
	 */
	private function checkTargetsSupported(LeadConversionParams $params, array $targets): void
	{
		$linkedIds = $params->getLinkedIds();
		$requested = $params->targetEntityTypeIds ?? array_keys($linkedIds);
		$unsupported = array_diff($requested, $targets);
		if (empty($unsupported) && !empty($targets))
		{
			return;
		}

		$violations = [];
		foreach ($unsupported as $entityTypeId)
		{
			$field = match (true)
			{
				$entityTypeId === \CCrmOwnerType::Contact && isset($linkedIds[$entityTypeId]) => 'contactId',
				$entityTypeId === \CCrmOwnerType::Company && isset($linkedIds[$entityTypeId]) => 'companyId',
				default => 'entityTypeIds',
			};
			$violations[] = new FieldViolation($entityTypeId, $field, $field, '');
		}
		if (empty($violations))
		{
			$violations[] = new FieldViolation(0, 'entityTypeIds', 'entityTypeIds', '');
		}

		throw new LeadConversionException(LeadConversionException::TARGET_NOT_SUPPORTED, $violations);
	}

	/**
	 * A deal with the lead in it is left by a conversion that failed after the deal: the only one is linked
	 * instead of creating another one, as a client bound to the lead.
	 *
	 * @param int[] $leadDealIds
	 */
	private function getLinkableLeadDealId(UserPermissions $permissions, array $leadDealIds): int
	{
		if (count($leadDealIds) !== 1)
		{
			return 0;
		}

		$dealId = $leadDealIds[0];
		$isLinkable =
			$permissions->item()->canRead(\CCrmOwnerType::Deal, $dealId)
			&& $permissions->item()->canUpdate(\CCrmOwnerType::Deal, $dealId)
		;

		return $isLinkable ? $dealId : 0;
	}

	/**
	 * Of several deals of the lead the method does not choose, and a new one would be a duplicate,
	 * so a deal of the lead that cannot be linked is a conflict; the details name the deals the user may read.
	 *
	 * @param int[] $leadDealIds
	 * @return array{0: FieldViolation[], 1: ConvertedEntity[]}
	 */
	private function findLeadDealConflict(UserPermissions $permissions, array $leadDealIds, int $leadDealId): array
	{
		if (empty($leadDealIds) || $leadDealId > 0)
		{
			return [[], []];
		}

		$deals = array_map(
			static fn(int $id): ConvertedEntity
				=> new ConvertedEntity(\CCrmOwnerType::Deal, $id, ConversionAction::Linked),
			$leadDealIds,
		);

		return [
			[new FieldViolation(\CCrmOwnerType::Deal, 'entityTypeIds', 'entityTypeIds', '')],
			$this->filterReadable($permissions, $deals),
		];
	}

	/**
	 * The converter takes a contact or a company already bound to the lead over the one to link,
	 * so linking another one is refused; the details name the bound one if the user may read it.
	 * A conflict over the deal of the lead is refused together with it.
	 *
	 * @param array<int, int> $linkedIds
	 * @param array{0: FieldViolation[], 1: ConvertedEntity[]} $leadDealConflict
	 * @throws LeadConversionException
	 */
	private function checkLinkedEntitiesNotReplaced(
		UserPermissions $permissions,
		int $leadId,
		array $linkedIds,
		array $leadDealConflict,
	): void
	{
		$violations = [];
		$entities = [];
		foreach ($linkedIds as $entityTypeId => $id)
		{
			$boundId = $this->adapter->getBoundChildId($leadId, $entityTypeId);
			if ($boundId > 0 && $boundId !== $id)
			{
				$field = $entityTypeId === \CCrmOwnerType::Contact ? 'contactId' : 'companyId';
				$violations[] = new FieldViolation($entityTypeId, $field, $field, '');
				if ($permissions->item()->canRead($entityTypeId, $boundId))
				{
					$entities[] = new ConvertedEntity($entityTypeId, $boundId, ConversionAction::Linked);
				}
			}
		}
		[$dealViolations, $dealEntities] = $leadDealConflict;
		$violations = [...$violations, ...$dealViolations];
		$entities = [...$entities, ...$dealEntities];

		if (!empty($violations))
		{
			throw new LeadConversionException(LeadConversionException::LINKED_ENTITY_CONFLICT, $violations, $entities);
		}
	}

	/**
	 * Refusal details must not reveal entities the user may not read.
	 *
	 * @param ConvertedEntity[] $entities
	 * @return ConvertedEntity[]
	 */
	private function filterReadable(UserPermissions $permissions, array $entities): array
	{
		return array_values(array_filter(
			$entities,
			static fn(ConvertedEntity $entity): bool => $permissions->item()->canRead(
				$entity->entityTypeId,
				$entity->id,
			),
		));
	}

	/**
	 * A linked entity the user cannot read is reported as missing, so the call does not reveal it exists.
	 * The converter writes the lead into the linked entity, so the user must also be allowed to update it.
	 *
	 * @param array<int, int> $linkedIds
	 * @throws LeadConversionException
	 */
	private function checkLinkedEntities(UserPermissions $permissions, array $linkedIds): void
	{
		$missing = [];
		foreach ($linkedIds as $entityTypeId => $id)
		{
			if (
				!$this->entityExists($entityTypeId, $id)
				|| !$permissions->item()->canRead($entityTypeId, $id)
				|| !$permissions->item()->canUpdate($entityTypeId, $id)
			)
			{
				$missing[] = new ConvertedEntity($entityTypeId, $id, ConversionAction::Linked);
			}
		}

		if (!empty($missing))
		{
			throw new LeadConversionException(LeadConversionException::LINKED_ENTITY_NOT_FOUND, entities: $missing);
		}
	}

	private function entityExists(int $entityTypeId, int $id): bool
	{
		$items = Container::getInstance()->getFactory($entityTypeId)?->getItems([
			'select' => ['ID'],
			'filter' => ['=ID' => $id],
			'limit' => 1,
		]);

		return !empty($items);
	}

	/**
	 * @param int[] $newTargets
	 * @throws LeadConversionException
	 */
	private function checkAddPermissions(
		UserPermissions $permissions,
		LeadConversionConfig $config,
		array $newTargets,
	): void
	{
		$denied = [];
		$invalid = [];
		foreach ($newTargets as $entityTypeId)
		{
			if ($entityTypeId !== \CCrmOwnerType::Deal)
			{
				if (!$permissions->entityType()->canAddItems($entityTypeId))
				{
					$title = (string)\CCrmOwnerType::GetDescription($entityTypeId);
					$denied[] = new FieldViolation($entityTypeId, '', $title, '');
				}

				continue;
			}

			$categoryId = $this->getDealCategoryId($config);
			$category = Container::getInstance()->getFactory(\CCrmOwnerType::Deal)?->getCategory($categoryId);
			if ($category === null)
			{
				$invalid[] = new FieldViolation(
					0,
					'categoryId',
					'categoryId',
					CategoryError::CATEGORY_NOT_FOUND->getMessage(),
				);

				continue;
			}

			if (!$permissions->entityType()->canAddItemsInCategory(\CCrmOwnerType::Deal, $categoryId))
			{
				$denied[] = new FieldViolation(
					\CCrmOwnerType::Deal,
					'CATEGORY_ID',
					$this->adapter->getFieldTitle(\CCrmOwnerType::Deal, 'CATEGORY_ID'),
					(string)$category->getName(),
				);
			}
		}

		if (!empty($denied))
		{
			throw new LeadConversionException(LeadConversionException::TARGET_CREATE_ACCESS_DENIED, $denied);
		}
		if (!empty($invalid))
		{
			throw new LeadConversionException(LeadConversionException::TARGET_FIELDS_INVALID, $invalid);
		}
	}

	private function getDealCategoryId(LeadConversionConfig $config): int
	{
		return (int)($config->getEntityInitData(\CCrmOwnerType::Deal)['categoryId'] ?? 0);
	}

	/**
	 * @param int[] $newTargets
	 * @return array<int, array<string, mixed>> target => the mapped fields with the overrides over them
	 */
	private function mapNewTargets(LeadConversionParams $params, LeadConversionConfig $config, array $newTargets): array
	{
		$result = [];
		foreach ($newTargets as $entityTypeId)
		{
			$result[$entityTypeId] = array_merge(
				$this->adapter->mapTargetFields($config, $params->leadId, $entityTypeId),
				$params->overrides[$entityTypeId] ?? [],
			);
		}

		return $result;
	}

	/**
	 * The converter silently puts a deal with a stage of another funnel into the first stage of its own.
	 *
	 * @param array<int, array<string, mixed>> $targetFields
	 * @throws LeadConversionException
	 */
	private function checkTargetStages(LeadConversionConfig $config, array $targetFields): void
	{
		$stageId = (string)($targetFields[\CCrmOwnerType::Deal]['STAGE_ID'] ?? '');
		if ($stageId === '')
		{
			return;
		}

		$factory = Container::getInstance()->getFactory(\CCrmOwnerType::Deal);
		$stages = $factory?->getStages($this->getDealCategoryId($config));
		if ($stages !== null && in_array($stageId, $stages->getStatusIdList(), true))
		{
			return;
		}

		throw new LeadConversionException(
			LeadConversionException::TARGET_FIELDS_INVALID,
			[
				new FieldViolation(
					\CCrmOwnerType::Deal,
					'STAGE_ID',
					$this->adapter->getFieldTitle(\CCrmOwnerType::Deal, 'STAGE_ID'),
					'',
				),
			],
		);
	}

	/**
	 * The converter creates the targets without a check of the rights, while the rights to add a deal
	 * may depend on its stage, and the right to add only own entities allows no other responsible.
	 * Each new target is checked with the values it would be created with; a refusal names the field
	 * that is denied, or the target alone when no field is to blame.
	 *
	 * The responsible taken from the lead is kept as by the card button; only an explicit one is checked.
	 *
	 * @param array<int, array<string, mixed>> $targetFields
	 * @throws LeadConversionException
	 */
	private function checkItemAddPermissions(
		UserPermissions $permissions,
		LeadConversionConfig $config,
		LeadConversionParams $params,
		array $targetFields,
	): void
	{
		$userId = $params->userId;
		$denied = [];
		foreach ($targetFields as $entityTypeId => $fields)
		{
			$factory = Container::getInstance()->getFactory($entityTypeId);
			$permissionFields = self::PERMISSION_FIELDS[$entityTypeId] ?? [];
			if ($factory === null || empty($permissionFields))
			{
				continue;
			}

			$data = array_intersect_key($fields, array_flip($permissionFields));
			if ((int)($data['ASSIGNED_BY_ID'] ?? 0) <= 0)
			{
				// as on an add without the responsible
				$data['ASSIGNED_BY_ID'] = $userId;
			}
			if ($entityTypeId === \CCrmOwnerType::Deal)
			{
				$data['CATEGORY_ID'] = $this->getDealCategoryId($config);
			}

			$item = $factory->createItem();
			$item->setFromCompatibleData($data);
			if ($entityTypeId === \CCrmOwnerType::Deal)
			{
				$stageId = (string)($data['STAGE_ID'] ?? '');
				$item->setStageId(
					$stageId !== '' ? $stageId : (string)\CCrmDeal::GetStartStageID($data['CATEGORY_ID']),
				);
			}

			$deniedFields = [];
			$assignedById = (int)($params->overrides[$entityTypeId]['ASSIGNED_BY_ID'] ?? 0);
			if (
				$assignedById > 0
				&& $assignedById !== $userId
				&& $permissions->item()->canAddOnlySelfAssignedItems($item)
			)
			{
				$deniedFields[] = 'ASSIGNED_BY_ID';
			}
			if (!$permissions->item()->canAddItem($item))
			{
				$deniedFields[] = $this->isStageDenied($permissions, $item) ? 'STAGE_ID' : '';
			}

			foreach ($deniedFields as $field)
			{
				$denied[] = new FieldViolation(
					$entityTypeId,
					$field,
					$field === ''
						? (string)\CCrmOwnerType::GetDescription($entityTypeId)
						: $this->adapter->getFieldTitle($entityTypeId, $field),
					'',
				);
			}
		}

		if (!empty($denied))
		{
			throw new LeadConversionException(LeadConversionException::TARGET_CREATE_ACCESS_DENIED, $denied);
		}
	}

	private function isStageDenied(UserPermissions $permissions, Item $item): bool
	{
		return
			$item->hasField(Item::FIELD_NAME_STAGE_ID)
			&& !$permissions->stage()->canAddInStage(
				$item->getEntityTypeId(),
				$item->getCategoryIdForPermissions(),
				(string)$item->getStageId(),
			)
		;
	}

	/**
	 * @param int[] $newTargets
	 * @return array<int, array<string, string>> target => lead user field name => label
	 */
	private function collectUnsyncedUserFields(array $newTargets): array
	{
		$result = [];
		foreach ($newTargets as $entityTypeId)
		{
			$fields = $this->adapter->getUnsyncedUserFields($entityTypeId);
			if (!empty($fields))
			{
				$result[$entityTypeId] = $fields;
			}
		}

		return $result;
	}

	/**
	 * @param array<int, array<string, string>> $unsynced
	 * @return FieldViolation[]
	 */
	private function unsyncedViolations(array $unsynced): array
	{
		$violations = [];
		foreach ($unsynced as $entityTypeId => $fields)
		{
			foreach ($fields as $fieldName => $label)
			{
				$violations[] = new FieldViolation($entityTypeId, (string)$fieldName, $label, '');
			}
		}

		return $violations;
	}

	/**
	 * The fields each new target would be created with, checked the way the converter checks them on add.
	 *
	 * The unsynchronized user fields take no part: skipped ones are not copied, created ones are optional.
	 *
	 * @param array<int, array<string, mixed>> $targetFields new target => its mapped and overridden fields
	 * @param int[] $targets
	 * @param array<int, int> $clientIds linked or bound clients
	 * @param array<int, int[]> $leadClientIds the clients of a lead of a returning customer
	 * @param array<int, array<string, string>> $unsynced
	 * @return FieldViolation[]
	 */
	private function checkTargetFields(
		LeadConversionParams $params,
		array $targetFields,
		array $targets,
		array $clientIds,
		array $leadClientIds,
		array $unsynced,
	): array
	{
		$violations = [];
		foreach ($targetFields as $entityTypeId => $fields)
		{
			$fields = array_merge(
				$fields,
				$this->clientBindingStubs($entityTypeId, $targets, $clientIds, $leadClientIds),
			);
			$fields = array_diff_key($fields, $unsynced[$entityTypeId] ?? []);

			$violations = [
				...$violations,
				...$this->toViolations(
					$entityTypeId,
					$this->adapter->checkTargetFields($entityTypeId, $fields, $params->userId),
				),
			];
		}

		return $violations;
	}

	/**
	 * The client bindings the converter sets after the overrides: a deal gets the contact and the company,
	 * a contact gets the company. A deal of a returning customer gets the clients of the lead instead.
	 *
	 * @param int[] $targets
	 * @param array<int, int> $clientIds
	 * @param array<int, int[]> $leadClientIds
	 */
	private function clientBindingStubs(
		int $entityTypeId,
		array $targets,
		array $clientIds,
		array $leadClientIds,
	): array
	{
		if ($entityTypeId === \CCrmOwnerType::Deal && !empty($leadClientIds))
		{
			return array_filter([
				'CONTACT_IDS' => $leadClientIds[\CCrmOwnerType::Contact] ?? [],
				'COMPANY_ID' => $leadClientIds[\CCrmOwnerType::Company][0] ?? 0,
			]);
		}

		$clientTypes = match ($entityTypeId)
		{
			\CCrmOwnerType::Deal => ['CONTACT_ID' => \CCrmOwnerType::Contact, 'COMPANY_ID' => \CCrmOwnerType::Company],
			\CCrmOwnerType::Contact => ['COMPANY_ID' => \CCrmOwnerType::Company],
			default => [],
		};

		$stubs = [];
		foreach ($clientTypes as $fieldName => $clientTypeId)
		{
			if (in_array($clientTypeId, $targets, true))
			{
				$clientId = $clientIds[$clientTypeId] ?? 0;
				$stubs[$fieldName] = $clientId > 0 ? $clientId : self::CREATED_CLIENT_PLACEHOLDER_ID;
			}
		}

		return $stubs;
	}

	/**
	 * @param array<int, int> $linkedIds the entities passed to link and the deal of the lead
	 * @param array<int, int[]> $leadClientIds the clients of a lead of a returning customer, put into its deal
	 * @throws LeadConversionException
	 */
	private function execute(
		LeadConversionParams $params,
		LeadConversionConfig $config,
		array $linkedIds,
		array $leadClientIds,
	): LeadConversionResult
	{
		$run = $this->adapter->execute(
			$config,
			$params->leadId,
			$params->userId,
			$params->overrides,
			$linkedIds,
		);
		$entities = [...$this->toLinkedEntities($leadClientIds), ...$run->getEntities()];
		$isLeadConverted = $this->adapter->isLeadConverted($params->leadId);

		if ($run->error === null && $run->productRowsError === null && $isLeadConverted)
		{
			return new LeadConversionResult($params->leadId, $entities);
		}

		$created = array_filter(
			$entities,
			static fn(ConvertedEntity $entity): bool => $entity->action === ConversionAction::Created,
		);
		$isWritten = !empty($created) || $isLeadConverted;
		$failedStep = $this->getFailedStep($run, $isLeadConverted);

		if ($isWritten || ($run->error !== null && !$run->error instanceof EntityConversionException))
		{
			$this->logFailure($params->leadId, $run, $entities);
		}

		if (!$isWritten)
		{
			throw new LeadConversionException(
				LeadConversionException::CONVERSION_FAILED,
				failedStep: $failedStep,
				previous: $run->error,
			);
		}

		throw new LeadConversionException(
			LeadConversionException::CONVERSION_PARTIALLY_APPLIED,
			[],
			$entities,
			$failedStep,
			$isLeadConverted,
			$run->error,
		);
	}

	/**
	 * @param array<int, int[]> $clientIds
	 * @return ConvertedEntity[] in the order the converter processes them: company, contact
	 */
	private function toLinkedEntities(array $clientIds): array
	{
		$result = [];
		foreach ([\CCrmOwnerType::Company, \CCrmOwnerType::Contact] as $entityTypeId)
		{
			foreach ($clientIds[$entityTypeId] ?? [] as $id)
			{
				$result[] = new ConvertedEntity($entityTypeId, $id, ConversionAction::Linked);
			}
		}

		return $result;
	}

	/**
	 * The phase that threw, else the lead that kept its status, else the product rows of the created deal.
	 */
	private function getFailedStep(AdapterRun $run, bool $isLeadConverted): FailedStep
	{
		if ($run->error !== null)
		{
			return new FailedStep(
				$run->failedEntityTypeId ?? \CCrmOwnerType::Lead,
				$this->getErrorMessage($run->error),
			);
		}

		if (!$isLeadConverted)
		{
			return new FailedStep(\CCrmOwnerType::Lead, '');
		}

		return new FailedStep(\CCrmOwnerType::Deal, (string)$run->productRowsError);
	}

	/**
	 * Only the converter's own reasons reach the caller; the text of anything else stays in the log.
	 */
	private function getErrorMessage(\Throwable $error): string
	{
		if (!$error instanceof EntityConversionException)
		{
			return '';
		}

		$message = self::plainText((string)$error->getExtendedMessage());

		return $message !== '' ? $message : self::plainText((string)$error->getLocalizedMessage());
	}

	/**
	 * @param ConvertedEntity[] $entities
	 */
	private function logFailure(int $leadId, AdapterRun $run, array $entities): void
	{
		Container::getInstance()->getLogger('Default')->error(
			'LeadConversionService: the conversion of lead {leadId} failed',
			[
				'leadId' => $leadId,
				'error' => $run->error ? get_class($run->error) . ': ' . $run->error->getMessage() : null,
				'productRowsError' => $run->productRowsError,
				'entities' => array_map(
					static fn(ConvertedEntity $entity): string
						=> "{$entity->entityTypeId}:{$entity->id}:{$entity->action->value}",
					$entities,
				),
			],
		);
	}

	/**
	 * @param array<string, string> $errors field => message
	 * @return FieldViolation[]
	 */
	private function toViolations(int $entityTypeId, array $errors): array
	{
		$violations = [];
		foreach ($errors as $field => $message)
		{
			$field = (string)$field;
			$violations[] = new FieldViolation(
				$entityTypeId,
				$field,
				$this->adapter->getFieldTitle($entityTypeId, $field),
				$message,
			);
		}

		return $violations;
	}

	private static function plainText(string $html): string
	{
		return trim(preg_replace('/\s+/', ' ', strip_tags($html)));
	}
}
