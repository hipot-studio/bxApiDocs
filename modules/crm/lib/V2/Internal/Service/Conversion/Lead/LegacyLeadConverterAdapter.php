<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Conversion\Lead;

use Bitrix\Crm\Binding\LeadContactTable;
use Bitrix\Crm\Conversion\EntityConversionMapper;
use Bitrix\Crm\Conversion\LeadConversionConfig;
use Bitrix\Crm\Conversion\LeadConversionMapper;
use Bitrix\Crm\Conversion\LeadConversionPhase;
use Bitrix\Crm\Conversion\LeadConversionScheme;
use Bitrix\Crm\Conversion\LeadConversionType;
use Bitrix\Crm\Conversion\LeadConverter;
use Bitrix\Crm\PhaseSemantics;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Settings\ConversionSettings;
use Bitrix\Crm\Synchronization\UserFieldSynchronizer;

/**
 * The only place of CRM V2 that knows the legacy lead converter: its config, its user context,
 * its phases and its result data.
 *
 * A transitional bridge: it goes away once lead conversion moves to factories.
 *
 * @internal
 */
class LegacyLeadConverterAdapter
{
	/** The order the converter creates the targets in. */
	private const PHASE_ORDER = [
		\CCrmOwnerType::Company,
		\CCrmOwnerType::Contact,
		\CCrmOwnerType::Deal,
	];

	/** The converter phase that creates each target. */
	private const PHASE_ENTITY_TYPES = [
		LeadConversionPhase::COMPANY_CREATION => \CCrmOwnerType::Company,
		LeadConversionPhase::CONTACT_CREATION => \CCrmOwnerType::Contact,
		LeadConversionPhase::DEAL_CREATION => \CCrmOwnerType::Deal,
	];

	public function buildConfig(LeadConversionParams $params): LeadConversionConfig
	{
		$config = LeadConversionConfig::load() ?? LeadConversionConfig::getDefault();
		$linkedIds = $params->getLinkedIds();

		foreach ($config->getItems() as $item)
		{
			$entityTypeId = (int)$item->getEntityTypeID();
			$isActive = $params->targetEntityTypeIds === null
				? $item->isActive() && in_array($entityTypeId, LeadConversionParams::SUPPORTED_TARGETS, true)
				: in_array($entityTypeId, $params->targetEntityTypeIds, true)
			;
			$item->setActive($isActive || isset($linkedIds[$entityTypeId]));
		}

		$dealItem = $config->getItem(\CCrmOwnerType::Deal);
		if ($dealItem !== null)
		{
			$initData = $dealItem->getInitData();
			// Not the funnel of the conversion settings: an API call lands where crm.deal.add would.
			$initData['categoryId'] = $params->categoryId ?? $this->getDefaultDealCategoryId();
			$dealItem->setInitData($initData);
		}

		$config->enablePermissionCheck(true);

		return $config;
	}

	public function isAutocreationEnabled(): bool
	{
		return ConversionSettings::getCurrent()->isAutocreationEnabled();
	}

	/**
	 * @return int[] the targets the converter will process for this lead, in its order
	 */
	public function resolveTargetEntityTypeIds(LeadConversionConfig $config, int $leadId): array
	{
		$conversionTypeId = LeadConversionType::resolveByEntityID($leadId);

		$result = [];
		foreach (self::PHASE_ORDER as $entityTypeId)
		{
			if (
				$config->getItem($entityTypeId)?->isActive()
				&& LeadConversionScheme::isTargetTypeSupported($entityTypeId, ['TYPE_ID' => $conversionTypeId])
			)
			{
				$result[] = $entityTypeId;
			}
		}

		return $result;
	}

	/**
	 * A contact or a company already bound to the lead: the converter reuses it instead of creating one.
	 */
	public function getBoundChildId(int $leadId, int $entityTypeId): int
	{
		$filter = ['=LEAD_ID' => $leadId, 'CHECK_PERMISSIONS' => 'N'];
		$navigation = ['nTopCount' => 1];

		$dbResult = match ($entityTypeId)
		{
			\CCrmOwnerType::Contact => \CCrmContact::GetListEx([], $filter, false, $navigation, ['ID']),
			\CCrmOwnerType::Company => \CCrmCompany::GetListEx([], $filter, false, $navigation, ['ID']),
			default => null,
		};

		$row = $dbResult ? $dbResult->Fetch() : null;

		return is_array($row) ? (int)$row['ID'] : 0;
	}

	/**
	 * The clients of a lead of a returning customer: the converter puts them into the deal as they are.
	 *
	 * @return array<int, int[]> client entity type id => ids; empty for a lead of a new customer
	 */
	public function getReturnCustomerClientIds(int $leadId): array
	{
		if (LeadConversionType::resolveByEntityID($leadId) !== LeadConversionType::RETURNING_CUSTOMER)
		{
			return [];
		}

		$lead = \CCrmLead::GetListEx(
			[],
			['=ID' => $leadId, 'CHECK_PERMISSIONS' => 'N'],
			false,
			false,
			['ID', 'COMPANY_ID'],
		)->Fetch();
		$companyId = is_array($lead) ? (int)($lead['COMPANY_ID'] ?? 0) : 0;

		return array_filter([
			\CCrmOwnerType::Company => $companyId > 0 ? [$companyId] : [],
			\CCrmOwnerType::Contact => array_map('intval', LeadContactTable::getLeadContactIDs($leadId)),
		]);
	}

	/**
	 * The fields the converter would create the target with, but without copies of the lead files.
	 */
	public function mapTargetFields(LeadConversionConfig $config, int $leadId, int $entityTypeId): array
	{
		$fields = $this->createMapper($leadId)->map(
			LeadConverter::getMap($entityTypeId),
			[
				'INIT_DATA' => $config->getEntityInitData($entityTypeId),
				'CHECK_CATALOG_PRICES' => $config->isPermissionCheckEnabled(),
				'ENABLE_FILES' => false,
			],
		);

		return is_array($fields) ? $fields : [];
	}

	/**
	 * @return array<string, string> field => message; an error that names no field is keyed by ''
	 */
	public function checkTargetFields(int $entityTypeId, array $fields, int $userId): array
	{
		$entity = match ($entityTypeId)
		{
			\CCrmOwnerType::Deal => new \CCrmDeal(false),
			\CCrmOwnerType::Contact => new \CCrmContact(false),
			\CCrmOwnerType::Company => new \CCrmCompany(false),
		};

		$options = [
			'USER_ID' => $userId,
			'CURRENT_USER' => $userId,
			'DISABLE_USER_FIELD_CHECK' => false,
		];
		if ($entity->CheckFields($fields, false, $options))
		{
			return [];
		}

		return self::collectCheckErrors($entity->GetCheckExceptions(), $entity->getLastError());
	}

	/**
	 * The lead fields required for its final status, the same check the conversion button runs first.
	 *
	 * @return array<string, string> field => message
	 */
	public function checkLeadFinalFields(int $leadId): array
	{
		$entity = new \CCrmLead(false);
		$fields = ['STATUS_ID' => 'CONVERTED'];
		if ($entity->CheckFields($fields, $leadId))
		{
			return [];
		}

		return self::collectCheckErrors($entity->GetCheckExceptions(), $entity->getLastError());
	}

	/**
	 * @return array<string, string> lead user field name => label
	 */
	public function getUnsyncedUserFields(int $dstEntityTypeId): array
	{
		$result = [];
		foreach (UserFieldSynchronizer::getSynchronizationFields(\CCrmOwnerType::Lead, $dstEntityTypeId) as $field)
		{
			$label = (string)UserFieldSynchronizer::getFieldLabel($field);
			$result[$field['FIELD_NAME']] = $label !== '' ? $label : $field['FIELD_NAME'];
		}

		return $result;
	}

	public function applyUserFieldsSync(int $dstEntityTypeId, UserFieldsSyncMode $mode): void
	{
		if ($mode === UserFieldsSyncMode::Create)
		{
			UserFieldSynchronizer::synchronize(\CCrmOwnerType::Lead, $dstEntityTypeId);

			// The check has already read the map and the converter keeps it for the process:
			// without the new fields in it their values stay in the lead.
			$map = LeadConverter::getMap($dstEntityTypeId);
			EntityConversionMapper::updateMap($map);
			$map->save();
		}
		else
		{
			UserFieldSynchronizer::markAsSynchronized(\CCrmOwnerType::Lead, $dstEntityTypeId);
		}
	}

	/**
	 * Runs the converter the way the conversion wizard does, on behalf of the user.
	 *
	 * @param array<int, array<string, mixed>> $overrides target entity type id => fields over the mapped ones
	 * @param array<int, int> $linkedIds target entity type id => existing entity to link instead of creating one
	 */
	public function execute(
		LeadConversionConfig $config,
		int $leadId,
		int $userId,
		array $overrides,
		array $linkedIds = [],
	): AdapterRun
	{
		$converter = $this->createConverter($config);
		$converter->setEntityID($leadId);
		$converter->setUserPermissions(\CCrmPerms::GetUserPermissions($userId));
		// The parameterized workflows ask the user for values in the UI; without a form they start
		// with the default values, as on a creation over REST.
		$converter->enableBizProcCheck(false);

		$contextData = ['USER_ID' => $userId];
		foreach ($linkedIds as $entityTypeId => $id)
		{
			// Without ENABLE_MERGE the converter only links the entity and leaves its fields as they are.
			$contextData[\CCrmOwnerType::ResolveName((int)$entityTypeId)] = (int)$id;
		}
		foreach ($overrides as $entityTypeId => $fields)
		{
			$contextData['OVERRIDE_FIELDS'][\CCrmOwnerType::ResolveName((int)$entityTypeId)] = $fields;
		}
		$converter->setContextData($contextData);

		$error = null;
		$failedEntityTypeId = null;
		try
		{
			$converter->initialize();
			// Like the wizard: a failed save of the product rows is reported and the lead is still converted.
			do
			{
				$converter->executePhase();
			}
			while ($converter->moveToNextPhase());
		}
		catch (\Throwable $exception)
		{
			$error = $exception;
			$failedEntityTypeId = self::PHASE_ENTITY_TYPES[(int)$converter->getCurrentPhase()] ?? \CCrmOwnerType::Lead;
		}

		$resultData = $converter->getResultData();
		$productRowsError = null;
		if (!empty($resultData['ERROR']))
		{
			$productRowsError = (string)($resultData['ERROR']['MESSAGE'] ?? '');
		}

		return new AdapterRun($resultData, $error, $failedEntityTypeId, $productRowsError);
	}

	/**
	 * What an earlier conversion of the lead left: its deals, and the contact and the company of the lead.
	 *
	 * The contact or the company is reported as created when it carries the lead as its source; that holds
	 * for the ones the converter created and also for a linked one that had no source before.
	 *
	 * @return ConvertedEntity[] in the order the converter creates them: company, contact, deals
	 */
	public function findConvertedEntities(int $leadId): array
	{
		$lead = \CCrmLead::GetListEx(
			[],
			['=ID' => $leadId, 'CHECK_PERMISSIONS' => 'N'],
			false,
			false,
			['ID', 'COMPANY_ID', 'CONTACT_ID'],
		)->Fetch();
		if (!is_array($lead))
		{
			return [];
		}

		$result = [];
		$clients = [
			\CCrmOwnerType::Company => (int)($lead['COMPANY_ID'] ?? 0),
			\CCrmOwnerType::Contact => (int)($lead['CONTACT_ID'] ?? 0),
		];
		foreach ($clients as $entityTypeId => $id)
		{
			if ($id <= 0)
			{
				continue;
			}

			$sourceLeadId = $this->getSourceLeadId($entityTypeId, $id);
			if ($sourceLeadId === null)
			{
				continue;
			}

			$action = $sourceLeadId === $leadId ? ConversionAction::Created : ConversionAction::Linked;
			$result[] = new ConvertedEntity($entityTypeId, $id, $action);
		}

		foreach ($this->findLeadDealIds($leadId) as $dealId)
		{
			$result[] = new ConvertedEntity(\CCrmOwnerType::Deal, $dealId, ConversionAction::Created);
		}

		return $result;
	}

	/**
	 * The deals created from the lead, a conversion that failed after the deal included.
	 *
	 * @return int[] in ascending order
	 */
	public function findLeadDealIds(int $leadId): array
	{
		$result = [];
		$deals = \CCrmDeal::GetListEx(
			['ID' => 'ASC'],
			['=LEAD_ID' => $leadId, 'CHECK_PERMISSIONS' => 'N'],
			false,
			false,
			['ID'],
		);
		while ($deal = $deals->Fetch())
		{
			$result[] = (int)$deal['ID'];
		}

		return $result;
	}

	/**
	 * The caption of a system field or a user field of the entity, or the code when it has none.
	 */
	public function getFieldTitle(int $entityTypeId, string $field): string
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory === null || $field === '')
		{
			return $field;
		}

		$title = $factory->getFieldsCollection()->getField($factory->getCommonFieldNameByMap($field))?->getTitle();

		return $title !== null && $title !== '' ? $title : $field;
	}

	public function getLeadStatusId(int $leadId): ?string
	{
		$row = \CCrmLead::GetListEx(
			[],
			['=ID' => $leadId, 'CHECK_PERMISSIONS' => 'N'],
			false,
			false,
			['ID', 'STATUS_ID'],
		)->Fetch();

		return is_array($row) && isset($row['STATUS_ID']) ? (string)$row['STATUS_ID'] : null;
	}

	public function isLeadConverted(int $leadId): bool
	{
		$statusId = $this->getLeadStatusId($leadId);

		return $statusId !== null && PhaseSemantics::isSuccess(\CCrmLead::GetSemanticID($statusId));
	}

	protected function createMapper(int $leadId): LeadConversionMapper
	{
		return new LeadConversionMapper($leadId);
	}

	protected function createConverter(LeadConversionConfig $config): LeadConverter
	{
		return new LeadConverter($config);
	}

	private function getDefaultDealCategoryId(): int
	{
		return (int)Container::getInstance()->getFactory(\CCrmOwnerType::Deal)?->getDefaultCategory()?->getId();
	}

	/**
	 * @return int|null the source lead of the client, 0 when it has none, null when the client is gone
	 */
	private function getSourceLeadId(int $entityTypeId, int $id): ?int
	{
		$filter = ['=ID' => $id, 'CHECK_PERMISSIONS' => 'N'];
		$row = match ($entityTypeId)
		{
			\CCrmOwnerType::Contact => \CCrmContact::GetListEx([], $filter, false, false, ['ID', 'LEAD_ID'])->Fetch(),
			\CCrmOwnerType::Company => \CCrmCompany::GetListEx([], $filter, false, false, ['ID', 'LEAD_ID'])->Fetch(),
		};

		return is_array($row) ? (int)($row['LEAD_ID'] ?? 0) : null;
	}

	/**
	 * @return array<string, string>
	 */
	private static function collectCheckErrors(array $checkExceptions, string $lastError): array
	{
		$errors = [];
		foreach ($checkExceptions as $exception)
		{
			if (!$exception instanceof \CAdminException)
			{
				continue;
			}

			foreach ($exception->GetMessages() as $message)
			{
				$errors[(string)($message['id'] ?? '')] = self::plainText((string)($message['text'] ?? ''));
			}
			$lastError = str_replace($exception->GetString(), '', $lastError);
		}

		// Some checks only append to the error text and name no field.
		$rest = self::plainText($lastError);
		if ($rest !== '' || empty($errors))
		{
			$errors[''] = trim(($errors[''] ?? '') . ' ' . $rest);
		}

		return $errors;
	}

	private static function plainText(string $html): string
	{
		$text = preg_replace('#<br\s*/?>#i', "\n", $html);

		return trim(preg_replace('/\s*\n\s*/', '; ', trim(strip_tags($text))));
	}
}
