<?php

namespace Bitrix\Crm\Component\EntityList\ClientDataProvider;

use Bitrix\Crm\FieldMultiTable;
use Bitrix\Crm\Multifield;
use Bitrix\Crm\Service\Display;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Display\Field;
use Bitrix\Crm\UserField\Visibility\VisibilityManager;
use Bitrix\Main\Localization\Loc;

class KanbanDataProvider extends \Bitrix\Crm\Component\EntityList\ClientDataProvider
{
	public const OTHER_CONTACTS_FIELD_ID = 'CONTACT_OTHER_CONTACTS';

	private bool $isRelatedFieldsMode = false;

	/** @var array<string, array{select: string[], data: array}> sorted client IDs => the loaded clients */
	private array $clientsInfoCache = [];

	/**
	 * Fields of the deal kanban card from the related entities: multifields and "More contacts" in the popup,
	 * plain values for the card. Off by default, so other kanbans keep the former popup.
	 */
	public function setRelatedFieldsMode(bool $isEnabled): self
	{
		$this->isRelatedFieldsMode = $isEnabled;

		return $this;
	}

	public function getPopupFields(): array
	{
		if (!$this->hasPermissions() || $this->isBindingClosed())
		{
			return [];
		}

		$headers = $this->isRelatedFieldsMode
			? array_merge($this->getBaseHeaders(), $this->getMultifieldsHeaders(), $this->getUfHeaders())
			: array_merge($this->getBaseHeaders(), $this->getUfHeaders())
		;
		$result = [];
		$closedFieldIds = $this->getClosedFieldIds();

		foreach ($headers as $header)
		{
			if (isset($closedFieldIds[$header['id']]))
			{
				continue;
			}

			$result[$header['id']] = [
				'ID' => 'field_' . $header['id'],
				'TYPE' => isset($header['type']) ? strtoupper($header['type']) : 'STRING',
				'NAME' => $header['id'],
				'LABEL' => htmlspecialcharsback($header['name']), // will be escaped by frontend
			];
		}

		if ($this->isRelatedFieldsMode && $this->clientEntityTypeId === \CCrmOwnerType::Contact)
		{
			$result[self::OTHER_CONTACTS_FIELD_ID] = [
				'ID' => 'field_' . self::OTHER_CONTACTS_FIELD_ID,
				'TYPE' => 'STRING',
				'NAME' => self::OTHER_CONTACTS_FIELD_ID,
				'LABEL' => (string)Loc::getMessage('CRM_KANBAN_DATA_PROVIDER_OTHER_CONTACTS'),
			];
		}

		return $result;
	}

	/**
	 * Plain text values of the fields of the clients. Clients the current user may not read are not returned.
	 *
	 * @param int[] $clientIds
	 * @param string[] $fieldIds Field IDs with the prefix of the client, e.g. CONTACT_PHONE, CONTACT_POST.
	 *
	 * @return array<int, array<string, list<array{value: string, title: string}>>> Client ID => field ID => values.
	 */
	public function loadRelatedValues(array $clientIds, array $fieldIds): array
	{
		$clientIds = array_values(array_unique(array_filter(
			array_map('intval', $clientIds),
			static fn(int $id): bool => $id > 0,
		)));
		if (empty($clientIds) || empty($fieldIds) || !$this->hasPermissions())
		{
			return [];
		}

		$prefix = $this->fieldHelper->getFieldPrefix();
		$multifieldTypes = \CCrmFieldMulti::GetEntityTypeList();
		$fields = [];
		$multifields = [];
		foreach (array_unique($fieldIds) as $fieldId)
		{
			$fieldId = (string)$fieldId;
			if (!str_starts_with($fieldId, $prefix) || $fieldId === self::OTHER_CONTACTS_FIELD_ID)
			{
				continue;
			}

			$fieldIdWithoutPrefix = $this->fieldHelper->getFieldIdWithoutPrefix($fieldId);
			if (isset($multifieldTypes[$fieldIdWithoutPrefix]))
			{
				$multifields[$fieldIdWithoutPrefix] = $fieldId;
			}
			else
			{
				$fields[$fieldIdWithoutPrefix] = $fieldId;
			}
		}
		$fields = $this->removeNotVisibleUserFields($fields);

		$clientsInfo = $this->loadClientsInfoForSelect($clientIds, array_keys($fields));
		$isAccessibleFieldId = $this->fieldHelper->addPrefixToFieldId('IS_ACCESSIBLE');
		$accessibleIds = [];
		foreach ($clientsInfo as $clientId => $client)
		{
			if (!empty($client[$isAccessibleFieldId]))
			{
				$accessibleIds[] = (int)$clientId;
			}
		}
		if (empty($accessibleIds))
		{
			return [];
		}

		$result = [];
		foreach ($this->loadPlainValues($clientsInfo, $accessibleIds, $fields) as $clientId => $values)
		{
			$result[$clientId] = $values;
		}

		if (!empty($multifields))
		{
			foreach ($this->loadRawMultifieldValues($accessibleIds, $multifields) as $clientId => $values)
			{
				$result[$clientId] = array_merge($result[$clientId] ?? [], $values);
			}
		}

		return $result;
	}

	/**
	 * @param array<string, string> $fields Field ID without the prefix => field ID with it.
	 *
	 * @return array<string, string> The same without the user fields hidden from the current user.
	 */
	private function removeNotVisibleUserFields(array $fields): array
	{
		$userFieldNames = array_filter(
			array_keys($fields),
			static fn(string $fieldName): bool => str_starts_with($fieldName, 'UF_'),
		);
		if (empty($userFieldNames))
		{
			return $fields;
		}

		$visibleUserFieldNames = VisibilityManager::filterNotAccessibleFields(
			$this->clientEntityTypeId,
			$userFieldNames,
			VisibilityManager::getUserAccessCodes(Container::getInstance()->getContext()->getUserId()),
		);

		return array_diff_key($fields, array_flip(array_diff($userFieldNames, $visibleUserFieldNames)));
	}

	protected function loadClientsInfo(array $clientIds): array
	{
		if (!$this->isRelatedFieldsMode)
		{
			return parent::loadClientsInfo($clientIds);
		}

		return $this->loadClientsInfoCached($clientIds);
	}

	/**
	 * Loads the clients with the given fields, sharing the query with appendResult() of the same page.
	 *
	 * @param int[] $clientIds
	 * @param string[] $fieldIds Field IDs without the prefix, not multifields.
	 */
	private function loadClientsInfoForSelect(array $clientIds, array $fieldIds): array
	{
		$multifieldTypes = array_merge(
			\CCrmFieldMulti::GetEntityTypeList(),
			\CCrmFieldMulti::GetEntityComplexList(),
		);
		// Multifields are read by loadRawMultifieldValues(), without the rendered HTML.
		$select = array_filter(
			$this->realSelectFields,
			static fn($fieldId): bool => !isset($multifieldTypes[$fieldId]),
		);

		$savedSelect = $this->realSelectFields;
		$this->realSelectFields = array_values(array_unique(array_merge(
			$select,
			array_diff($fieldIds, [self::RAW_ID_FIELD]),
		)));
		try
		{
			return $this->loadClientsInfoCached($clientIds);
		}
		finally
		{
			$this->realSelectFields = $savedSelect;
		}
	}

	private function loadClientsInfoCached(array $clientIds): array
	{
		$clientIds = array_map('intval', $clientIds);
		sort($clientIds);
		$key = implode(',', array_unique($clientIds));

		$cached = $this->clientsInfoCache[$key] ?? null;
		if ($cached !== null && empty(array_diff($this->realSelectFields, $cached['select'])))
		{
			return $cached['data'];
		}

		$data = parent::loadClientsInfo($clientIds);
		$this->clientsInfoCache[$key] = [
			'select' => $this->realSelectFields,
			'data' => $data,
		];

		return $data;
	}

	/**
	 * @param array<int, array> $clientsInfo
	 * @param int[] $clientIds
	 * @param array<string, string> $fields Field ID without the prefix => field ID with it.
	 *
	 * @return array<int, array<string, list<array{value: string, title: string}>>>
	 */
	private function loadPlainValues(array $clientsInfo, array $clientIds, array $fields): array
	{
		$displayFields = array_intersect_key($this->getDisplayFields(), array_flip($fields));
		if (empty($displayFields))
		{
			return [];
		}

		// A row per value of a multiple field: the export context joins the values of a multiple field.
		$rows = [];
		$rowClientIds = [];
		foreach ($clientIds as $clientId)
		{
			$client = $clientsInfo[$clientId];
			$client[$this->fieldHelper->addPrefixToFieldId(self::RAW_ID_FIELD)] = $clientId;
			foreach ($displayFields as $fieldId => $displayField)
			{
				$value = $client['~' . $fieldId] ?? $client[$fieldId] ?? null;
				$values = is_array($value) ? array_values($value) : [$value];
				foreach ($values as $singleValue)
				{
					if ($singleValue === null || $singleValue === '' || $singleValue === false)
					{
						continue;
					}

					$rowId = count($rows) + 1;
					$rows[$rowId] = [$fieldId => is_array($value) ? [$singleValue] : $singleValue];
					$rowClientIds[$rowId] = $clientId;
				}
			}
		}

		if (empty($rows))
		{
			return [];
		}

		foreach ($displayFields as $displayField)
		{
			if (in_array($displayField->getId(), [
				$this->fieldHelper->addPrefixToFieldId('DATE_CREATE'),
				$this->fieldHelper->addPrefixToFieldId('DATE_MODIFY'),
			], true))
			{
				$displayField->setContext(Field::KANBAN_CONTEXT);
				$displayField->addDisplayParam('DATETIME_FORMAT', \CCrmDateTimeHelper::getDefaultDateTimeFormat());
			}
			else
			{
				$displayField->setContext(Field::EXPORT_CONTEXT);
			}
		}

		$result = [];
		$display = new Display($this->clientEntityTypeId, $displayFields);
		foreach ($display->processValues($rows) as $rowId => $values)
		{
			foreach ($values as $fieldId => $value)
			{
				$text = $this->toPlainText($value);
				if ($text !== '')
				{
					$result[$rowClientIds[$rowId]][$fieldId][] = ['value' => $text, 'title' => $text];
				}
			}
		}

		return $result;
	}

	/**
	 * @param int[] $clientIds
	 * @param array<string, string> $multifields Multifield type => field ID with the prefix.
	 *
	 * @return array<int, array<string, list<array{value: string, title: string, href?: string}>>>
	 */
	private function loadRawMultifieldValues(array $clientIds, array $multifields): array
	{
		$rows = FieldMultiTable::getList([
			'select' => ['ELEMENT_ID', 'TYPE_ID', 'VALUE_TYPE', 'VALUE'],
			'filter' => [
				'=ENTITY_ID' => \CCrmOwnerType::ResolveName($this->clientEntityTypeId),
				'@ELEMENT_ID' => $clientIds,
				'@TYPE_ID' => array_keys($multifields),
			],
			'order' => ['ID' => 'ASC'],
		]);

		$valueTypes = \CCrmFieldMulti::GetEntityTypes();
		$result = [];
		while ($row = $rows->fetch())
		{
			$value = trim((string)$row['VALUE']);
			if ($value === '')
			{
				continue;
			}

			$item = ['value' => $value, 'title' => $value];
			if ($row['TYPE_ID'] === Multifield\Type\Im::ID)
			{
				$item['valueType'] = (string)$row['VALUE_TYPE'];
			}
			if (in_array($row['TYPE_ID'], [Multifield\Type\Web::ID, Multifield\Type\Im::ID], true))
			{
				$linkTemplate = (string)($valueTypes[$row['TYPE_ID']][$row['VALUE_TYPE']]['LINK'] ?? '');
				$href = $this->getWebHref($value, $linkTemplate);
				if (
					$row['TYPE_ID'] === Multifield\Type\Im::ID
					&& preg_match('~^(skype:|viber://)~', $linkTemplate) === 1
				)
				{
					$href = str_replace('#VALUE_URL#', rawurlencode($value), $linkTemplate);
				}
				if ($href !== null)
				{
					$item['href'] = $href;
				}
			}

			$fieldId = $multifields[$row['TYPE_ID']];
			$result[(int)$row['ELEMENT_ID']][$fieldId][] = $item;
		}

		return $result;
	}

	/**
	 * The address a site leads to, like in the CRM: by the link template of its value type. A value with a scheme
	 * is an address by itself.
	 *
	 * @param string $linkTemplate LINK of the value type from CCrmFieldMulti::GetEntityTypes().
	 */
	private function getWebHref(string $value, string $linkTemplate): ?string
	{
		if (preg_match('~^https?://\S+$~i', $value) === 1)
		{
			return $value;
		}

		if (!str_contains($linkTemplate, '#VALUE_URL#'))
		{
			return null;
		}

		if (preg_match('~^https?://#VALUE_URL#$~i', $linkTemplate) === 1)
		{
			// The value is a host with an optional port and path, not a part of another address.
			$isAddress = preg_match('~^[^\s#/:?@\\\\]+(:\d+)?([#/?]\S*)?$~', $value) === 1;

			return $isAddress ? str_replace('#VALUE_URL#', $value, $linkTemplate) : null;
		}

		$templatePrefix = strstr($linkTemplate, '#VALUE_URL#', true);
		if (preg_match('~^https?://[^/?#\\\\]+/~i', $templatePrefix) === 1)
		{
			// The value is a path after the host of the template: as is, like in the CRM, but without characters
			// that break the address.
			if (str_starts_with($value, '//'))
			{
				return null;
			}

			$valueUrl = preg_replace_callback(
				'~[\p{C}\p{Z}\s"#<>\\\\^`{|}]~u',
				static fn(array $matches): string => rawurlencode($matches[0]),
				$value,
			);
			if ($valueUrl === null)
			{
				return null;
			}
		}
		else
		{
			$valueUrl = rawurlencode($value);
		}

		$href = str_replace('#VALUE_URL#', $valueUrl, $linkTemplate);

		return preg_match('~^https?://~i', $href) === 1 ? $href : null;
	}

	private function toPlainText(mixed $value): string
	{
		if (is_array($value))
		{
			$value = implode(', ', array_filter($value, 'is_scalar'));
		}

		if (!is_scalar($value))
		{
			return '';
		}

		return trim(htmlspecialcharsback(strip_tags((string)$value)));
	}

	/**
	 * Add values of client fields to $items result in kanban compatible format
	 *
	 * @param array $items
	 * @param array $fieldsToAdd
	 */
	public function appendResult(array &$items, array $fieldsToAdd): void
	{
		if ($this->isBindingClosed())
		{
			return;
		}

		if (empty($this->realSelectFields))
		{
			if ($this->addRawIdToSelect)
			{
				$this->addRawIdToResult($items);
			}
			return;
		}

		$entityTypeName = \CCrmOwnerType::ResolveName($this->clientEntityTypeId);
		$fieldPrefix = strtolower($entityTypeName);
		$clientFieldId = $this->fieldHelper->addPrefixToFieldId(self::ID_FIELD);
		$clientIds = $this->extractClientIds($items, $clientFieldId);
		if (empty($clientIds))
		{
			return;
		}
		$this->userPermissionsService->item()->preloadPermissionAttributes($this->clientEntityTypeId, $clientIds);

		$clientsInfo = $this->loadClientsInfo($clientIds);

		$rawIdFieldId = $this->fieldHelper->addPrefixToFieldId(self::RAW_ID_FIELD);

		$itemsWithClientsInfo = $items;
		foreach ($itemsWithClientsInfo as $id => $item)
		{
			$clientId = $item[$clientFieldId] ?? 0;
			if ($this->addRawIdToSelect && $clientId > 0)
			{
				$item[$rawIdFieldId] = $clientId;
			}
			if ($clientId > 0 && isset($clientsInfo[$clientId]))
			{
				$item = array_merge(
					$item,
					$clientsInfo[$clientId]
				);
			}
			$itemsWithClientsInfo[$id] = $item;
		}

		$allFields = $this->getPopupFields();

		foreach ($items as $id => $item)
		{
			$clientId = $item[$clientFieldId] ?? 0;
			if ($clientId > 0 && isset($clientsInfo[$clientId]))
			{
				$title = $this->formatTitle($clientsInfo[$clientId]);
				$items[$id][$fieldPrefix . 'Name'] = htmlspecialcharsbx($title);

				if ($clientsInfo[$clientId][$entityTypeName . '_IS_ACCESSIBLE'])
				{
					$items[$id][$fieldPrefix . 'Tooltip'] = \CCrmViewHelper::PrepareEntityBaloonHtml([
						'ENTITY_TYPE_ID' => $this->clientEntityTypeId,
						'ENTITY_ID' => $item[$clientFieldId],
						'TITLE' => $title,
						'PREFIX' => $entityTypeName . '_' . $item['ID'],
						'IS_RENDER_SCRIPT' => false,
					]);
				}
				else
				{
					$items[$id][$fieldPrefix . 'Tooltip'] = $items[$id][$fieldPrefix . 'Name'];
				}

				$items[$id]['ADDITIONAL_' . $entityTypeName . '_INFO'] = $this->getAdditionalClientInfo($clientsInfo[$clientId]);

				foreach ($fieldsToAdd as $fieldId)
				{
					if (
						isset($allFields[$fieldId])
						&& mb_strpos($fieldId, $this->fieldHelper->getFieldPrefix()) === 0
					)
					{
						$value = $itemsWithClientsInfo[$id][$fieldId] ?? '';
						if ($value !== '' && $value !== [])
						{
							$items[$id][$fieldId] = $value;
						}
					}
				}
			}
			else
			{
				$items[$id][$clientFieldId] = null;
			}
		}
	}

	public function normalizeFilter(array $filter): array
	{
		return $this->fieldHelper->normalizeFilter($filter);
	}

	protected function getAdditionalClientInfo(array $clientInfo): array
	{
		return [];
	}

	protected function getBaseFields(): array
	{
		$fields = [
			\CCrmOwnerType::Contact => [
				'PHOTO' => [
					'sort' => false,
				],
				'HONORIFIC' => [
					'sort' => false,
					'type' => 'list',
				],
				'NAME' => [],
				'LAST_NAME' => [],
				'SECOND_NAME' => [],
				'FULL_NAME' => [],
				'BIRTHDATE' => [
					'first_order' => 'desc',
					'type' => 'date',
				],
				'POST' => [],
				'TYPE_ID' => [
					'type' => 'list',
				],
				'ASSIGNED_BY_ID' => [
					'class' => 'username',
				],
				'COMMENTS' => [
					'sort' => false,
				],
				'SOURCE_ID' => [
					'type' => 'list',
				],
				'CREATED_BY_ID' => [],
				'DATE_CREATE' => [
					'first_order' => 'desc',
					'type' => 'date',
				],
				'MODIFY_BY_ID' => [],
				'DATE_MODIFY' => [
					'first_order' => 'desc',
					'type' => 'date',
				],
				'WEBFORM_ID' => [
					'type' => 'list',
				],
			],
			\CCrmOwnerType::Company => [
				'LOGO' => [
					'sort' => false,
				],
				'TITLE' => [],
				'COMPANY_TYPE' => [
					'type' => 'list',
				],
				'EMPLOYEES' => [
					'type' => 'list',
					'first_order' => 'desc',
				],
				'ASSIGNED_BY_ID' => [],
				'BANKING_DETAILS' => [
					'sort' => false,
				],
				'INDUSTRY' => [
					'type' => 'list',
				],
				'REVENUE' => [],
				'CURRENCY_ID' => [
					'type' => 'list',
				],
				'COMMENTS' => [
					'sort' => false,
				],
				'CREATED_BY_ID' => [],
				'DATE_CREATE' => [
					'first_order' => 'desc',
					'type' => 'date',
				],
				'MODIFY_BY_ID' => [],
				'DATE_MODIFY' => [
					'first_order' => 'desc',
					'type' => 'date',
				],
				'WEBFORM_ID' => [
					'type' => 'list',
				],
			],
		];

		return $fields[$this->clientEntityTypeId];
	}

	public function prepareFieldValue(string $fieldId, string $value): string
	{
		// all fields values will be prepared directly into kanban entity
		return $value;
	}
}
