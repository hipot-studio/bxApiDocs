<?php

namespace Bitrix\Crm\Kanban\RelatedFields;

use Bitrix\Crm\Component\EntityList\ClientDataProvider\KanbanDataProvider;
use Bitrix\Crm\Service\Container;
use CCrmOwnerType;

/**
 * Data of the related entities for all the cards of one deal kanban page: the fields of the primary contact and
 * of the company, "More contacts" and the fields of the parent elements.
 *
 * Every loader runs once per page and only when a field of its kind is selected, so the number of queries does
 * not depend on the number of the fields, of the cards and of the stages.
 */
final class PageEnricher
{
	public const ROW_KEY = '~RELATED_FIELDS';

	private const CONTACT_PREFIX = 'CONTACT_';
	private const COMPANY_PREFIX = 'COMPANY_';
	private const CONTACT_ID_FIELD = 'CONTACT_ID';
	private const COMPANY_ID_FIELD = 'COMPANY_ID';

	private readonly FieldDescriptorFactory $descriptorFactory;
	private readonly ContactBindingsLoader $contactBindingsLoader;
	private readonly OtherContactsBuilder $otherContactsBuilder;
	private readonly ParentValuesLoader $parentValuesLoader;

	/**
	 * @param \Closure(): (int[]|null)|null $categoryIdsOfTheBoard the pipelines of the board at the moment of the call,
	 *     for the settings of the system fields; none - every pipeline
	 */
	public function __construct(
		private readonly int $entityTypeId,
		private readonly KanbanDataProvider $contactDataProvider,
		private readonly KanbanDataProvider $companyDataProvider,
		?FieldDescriptorFactory $descriptorFactory = null,
		?ContactBindingsLoader $contactBindingsLoader = null,
		?OtherContactsBuilder $otherContactsBuilder = null,
		?ParentValuesLoader $parentValuesLoader = null,
		private readonly ?\Closure $categoryIdsOfTheBoard = null,
	)
	{
		$this->descriptorFactory = $descriptorFactory ?? new FieldDescriptorFactory();
		$this->contactBindingsLoader = $contactBindingsLoader ?? new ContactBindingsLoader();
		$this->otherContactsBuilder = $otherContactsBuilder ?? new OtherContactsBuilder();
		$this->parentValuesLoader = $parentValuesLoader ?? new ParentValuesLoader();
	}

	/**
	 * Whether the card field is a field of a related entity: its value is put by enrich() or not shown at all.
	 */
	public function isRelatedFieldCode(string $code): bool
	{
		return
			$code === KanbanDataProvider::OTHER_CONTACTS_FIELD_ID
			|| $this->isClientFieldCode($code, self::CONTACT_PREFIX, self::CONTACT_ID_FIELD)
			|| $this->isClientFieldCode($code, self::COMPANY_PREFIX, self::COMPANY_ID_FIELD)
			|| ParentFieldCode::parse($code) !== null
		;
	}

	/**
	 * Puts the elements of item.fields of the selected related fields into $row[ROW_KEY][$code] of every row.
	 * A field without a value, or of an entity the current user may not read, gets no element.
	 *
	 * @param array<int|string, array> $rows Rows of the deals of the page, with ID, CONTACT_ID and COMPANY_ID.
	 * @param string[] $selectedCodes Codes of the fields of the card.
	 */
	public function enrich(array &$rows, array $selectedCodes): void
	{
		foreach ($rows as $rowId => $row)
		{
			$rows[$rowId][self::ROW_KEY] = [];
		}

		if (empty($rows))
		{
			return;
		}

		$contactCodes = [];
		$companyCodes = [];
		$parentCodes = [];
		$isOtherContactsSelected = false;
		foreach (array_unique(array_map('strval', $selectedCodes)) as $code)
		{
			if ($code === KanbanDataProvider::OTHER_CONTACTS_FIELD_ID)
			{
				$isOtherContactsSelected = true;
			}
			elseif ($this->isClientFieldCode($code, self::CONTACT_PREFIX, self::CONTACT_ID_FIELD))
			{
				$contactCodes[] = $code;
			}
			elseif ($this->isClientFieldCode($code, self::COMPANY_PREFIX, self::COMPANY_ID_FIELD))
			{
				$companyCodes[] = $code;
			}
			elseif (($parsed = ParentFieldCode::parse($code)) !== null)
			{
				$parentCodes[$parsed['entityTypeId']][$parsed['fieldName']] = $code;
			}
		}

		if (!empty($contactCodes))
		{
			$this->appendClientFields(
				$rows,
				$this->contactDataProvider,
				CCrmOwnerType::Contact,
				FieldDescriptorFactory::OWNER_CONTACT,
				self::CONTACT_ID_FIELD,
				$contactCodes,
			);
		}

		if (!empty($companyCodes))
		{
			$this->appendClientFields(
				$rows,
				$this->companyDataProvider,
				CCrmOwnerType::Company,
				FieldDescriptorFactory::OWNER_COMPANY,
				self::COMPANY_ID_FIELD,
				$companyCodes,
			);
		}

		if ($isOtherContactsSelected)
		{
			$this->appendOtherContacts($rows);
		}

		if (!empty($parentCodes))
		{
			$this->appendParentFields($rows, $parentCodes);
		}
	}

	private function isClientFieldCode(string $code, string $prefix, string $clientIdField): bool
	{
		return
			str_starts_with($code, $prefix)
			&& $code !== $clientIdField
			&& $code !== KanbanDataProvider::OTHER_CONTACTS_FIELD_ID
		;
	}

	/**
	 * @param string[] $codes
	 */
	private function appendClientFields(
		array &$rows,
		KanbanDataProvider $provider,
		int $clientEntityTypeId,
		string $owner,
		string $clientIdField,
		array $codes,
	): void
	{
		$popupFields = $provider->getPopupFields();
		$codes = array_values(array_filter($codes, static fn(string $code): bool => isset($popupFields[$code])));

		$clientIdByRowId = $this->getClientIds($rows, $clientIdField);
		if (empty($codes) || empty($clientIdByRowId))
		{
			return;
		}

		$valuesByClientId = $provider->loadRelatedValues(array_values($clientIdByRowId), $codes);
		$ownerTitle = (string)CCrmOwnerType::GetDescription($clientEntityTypeId);

		foreach ($clientIdByRowId as $rowId => $clientId)
		{
			$clientValues = $valuesByClientId[$clientId] ?? null;
			if ($clientValues === null)
			{
				continue;
			}

			foreach ($codes as $code)
			{
				$descriptor = $this->descriptorFactory->create(
					$owner,
					$clientEntityTypeId,
					$clientId,
					$ownerTitle,
					$code,
					(string)($popupFields[$code]['LABEL'] ?? ''),
					(string)($popupFields[$code]['TYPE'] ?? ''),
					$clientValues[$code] ?? [],
				);
				if ($descriptor !== null)
				{
					$rows[$rowId][self::ROW_KEY][$code] = $descriptor;
				}
			}
		}
	}

	private function appendOtherContacts(array &$rows): void
	{
		$primaryContactIdByDealId = [];
		$dealUrlById = [];
		$router = Container::getInstance()->getRouter();
		foreach ($this->getClientIds($rows, self::CONTACT_ID_FIELD) as $rowId => $contactId)
		{
			$dealId = (int)$rows[$rowId]['ID'];
			$primaryContactIdByDealId[$dealId] = $contactId;

			$categoryId = isset($rows[$rowId]['CATEGORY_ID']) ? (int)$rows[$rowId]['CATEGORY_ID'] : null;
			$dealUrlById[$dealId] = (string)$router->getItemDetailUrl($this->entityTypeId, $dealId, $categoryId);
		}

		if (empty($primaryContactIdByDealId))
		{
			return;
		}

		$otherContacts = $this->otherContactsBuilder->build(
			$this->contactBindingsLoader->load($primaryContactIdByDealId),
			$dealUrlById,
		);

		foreach ($rows as $rowId => $row)
		{
			$data = $otherContacts[(int)($row['ID'] ?? 0)] ?? null;
			if ($data === null)
			{
				continue;
			}

			$rows[$rowId][self::ROW_KEY][KanbanDataProvider::OTHER_CONTACTS_FIELD_ID] = [
				'code' => KanbanDataProvider::OTHER_CONTACTS_FIELD_ID,
				'value' => null,
				'html' => false,
				'otherContacts' => $data,
			];
		}
	}

	/**
	 * @param array<int, array<string, string>> $parentCodes Parent type ID => field name => code of the field.
	 */
	private function appendParentFields(array &$rows, array $parentCodes): void
	{
		$rowIdByDealId = [];
		foreach ($rows as $rowId => $row)
		{
			$rowIdByDealId[(int)($row['ID'] ?? 0)] = $rowId;
		}

		$fieldNamesByParentTypeId = array_map('array_keys', $parentCodes);
		$parentsByDealId = $this->parentValuesLoader->load(
			$this->entityTypeId,
			array_keys($rowIdByDealId),
			$fieldNamesByParentTypeId,
			$this->categoryIdsOfTheBoard === null ? null : ($this->categoryIdsOfTheBoard)(),
		);
		if (empty($parentsByDealId))
		{
			return;
		}

		$container = Container::getInstance();
		foreach ($parentsByDealId as $dealId => $parents)
		{
			$rowId = $rowIdByDealId[$dealId] ?? null;
			if ($rowId === null)
			{
				continue;
			}

			foreach ($parents as $parentTypeId => $parent)
			{
				$factory = $container->getFactory((int)$parentTypeId);
				if ($factory === null)
				{
					continue;
				}

				$fieldsCollection = $factory->getFieldsCollection();
				foreach ($parentCodes[$parentTypeId] ?? [] as $fieldName => $code)
				{
					$field = $fieldsCollection->getField($fieldName);
					if ($field === null)
					{
						continue;
					}

					$descriptor = $this->descriptorFactory->create(
						FieldDescriptorFactory::OWNER_PARENT,
						(int)$parentTypeId,
						(int)$parent['id'],
						(string)$factory->getEntityDescription(),
						$code,
						(string)$field->getTitle(),
						(string)$field->getType(),
						$parent['values'][$fieldName] ?? [],
					);
					if ($descriptor !== null)
					{
						$rows[$rowId][self::ROW_KEY][$code] = $descriptor;
					}
				}
			}
		}
	}

	/**
	 * @return array<int|string, int> Row key => ID of the client, rows without the client are skipped.
	 */
	private function getClientIds(array $rows, string $clientIdField): array
	{
		$result = [];
		foreach ($rows as $rowId => $row)
		{
			$clientId = (int)($row[$clientIdField] ?? 0);
			if ($clientId > 0)
			{
				$result[$rowId] = $clientId;
			}
		}

		return $result;
	}
}
