<?php

namespace Bitrix\Crm\Integration\BizProc\Document\ValueCollection;

use Bitrix\Bizproc\Document\ValueCollection;
use Bitrix\Crm;
use Bitrix\Crm\Badge\Model\BadgeTable;
use Bitrix\Crm\Integration\BizProc\Document\TrackingFields;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\Collection;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Config\Option;

if (!Loader::includeModule('bizproc'))
{
	return;
}

abstract class Base extends ValueCollection
{
	private const TRACKING_PATH_FIELD_ID = TrackingFields::PREFIX . 'PATH';

	protected $typeId;
	protected $id;
	protected array $select = [];
	protected array $fieldGroups;
	protected bool $optimizationEnabled;

	public function __construct(int $typeId, int $id, array $select = ['*'])
	{
		$defaultValue = \Bitrix\Main\ModuleManager::isModuleInstalled('bitrix24') ? 'Y' : 'N';
		$this->optimizationEnabled = Option::get('bizproc', 'enable_getdocument_select', $defaultValue) === 'Y';

		$this->typeId = $typeId;
		$this->id = $id;
		$this->select = $select;

		$this->loadEntityValues();
	}

	abstract protected function processField(string $fieldId): bool;

	abstract protected function loadAdditionalValues(): void;

	protected function loadCommonFieldValues(): void
	{
		$handlers = [
			'form' => fn() => $this->loadFormValues(),
			'communication' => fn() => $this->loadCommunicationValues(),
			'badge' => fn() => $this->loadBadgeValues(),
			'assigned' => fn() => $this->loadAssignedByValues(),
			'created' => fn() => $this->loadCreatedByPrintable(),
		];

		foreach ($handlers as $key => $handler)
		{
			if ($this->fieldGroups[$key])
			{
				$handler();
			}
		}

		$this->loadCommonFields($this->fieldGroups['common']);
	}

	protected function loadValue(string $fieldId): void
	{
		$fieldProcessed = $this->processField($fieldId);

		if (!$fieldProcessed)
		{
			$this->loadEntityValues();
		}
	}

	abstract protected function loadEntityValues(): void;

	public function offsetGet($offset): mixed
	{
		if ($offset === null)
		{
			return null;
		}

		if (!array_key_exists($offset, $this->document))
		{
			$this->loadCommonValue($offset);
		}

		return parent::offsetGet($offset);
	}

	public function offsetExists($offset): bool
	{
		if ($offset === null)
		{
			return false;
		}

		if (!array_key_exists($offset, $this->document))
		{
			$this->loadCommonValue($offset);
		}

		return parent::offsetExists($offset);
	}

	public function toArray(): array
	{
		return $this->document;
	}

	protected function loadCommonValue($fieldId): void
	{
		if ($fieldId === 'OBSERVER_IDS')
		{
			$this->loadObserverValues();
		}
		elseif ($fieldId === 'CRM_ID')
		{
			$this->document[$fieldId] = \CCrmOwnerTypeAbbr::ResolveByTypeID($this->typeId) . '_' . $this->id;
		}
		elseif ($fieldId === 'URL')
		{
			/** @var \CCrmDocument $entity */
			[, $entity, $documentId] = \CCrmBizProcHelper::ResolveDocumentId($this->typeId, $this->id);
			$this->document[$fieldId] = call_user_func([$entity, 'GetDocumentAdminPage'], $documentId);
		}
		elseif ($fieldId === 'URL_BB')
		{
			$url = $this['URL'];
			$title = $this->wholeCaption();
			$this->document[$fieldId] = sprintf(
				'[url=%s]%s[/url]',
				$url,
				$title
			);
		}
		elseif ($fieldId === 'CREATED_BY_PRINTABLE')
		{
			$this->loadCreatedByPrintable();
		}
		elseif ($fieldId === 'TIME_CREATE')
		{
			$this->loadTimeCreateValues();
		}
		elseif (strpos($fieldId, 'ASSIGNED_BY') === 0)
		{
			$this->loadAssignedByValues();
		}
		elseif (strpos($fieldId, 'PRODUCT_IDS') === 0)
		{
			$this->loadProductValues();
		}
		elseif (strpos($fieldId, 'FORMS.') === 0)
		{
			$this->loadFormValues();
		}
		elseif (strpos($fieldId, 'COMMUNICATIONS.') === 0)
		{
			$this->loadCommunicationValues();
		}
		elseif (strpos($fieldId, 'BADGE.') === 0)
		{
			$this->loadBadgeValues();
		}
		elseif ($fieldId === 'TRACKING_SOURCE_ID')
		{
			$this->loadTrackingValues();
		}
		elseif (TrackingFields::isTrackingField($fieldId))
		{
			$this->loadTrackingFieldValues($this->getLazyTrackingFieldIds($fieldId));
		}
		else
		{
			$this->loadValue($fieldId);
		}
	}

	protected function getUserValues($id): ?array
	{
		if (!$id)
		{
			return null;
		}

		$id = \CBPHelper::StripUserPrefix($id);
		$userService = \CBPRuntime::getRuntime(true)->getUserService();

		return $userService->getUserInfo($id);
	}

	protected function loadAssignedByValues(
		string $fieldId = 'ASSIGNED_BY_ID',
		string $prefix = 'ASSIGNED_BY',
		bool $compatible = true
	): void
	{
		$user = $this->getUserValues($this->document[$fieldId]);
		if (!$user)
		{
			return;
		}

		$compatibleDelimiter = $compatible ? '_' : '.';

		//compatible fields
		$this->document[$prefix . $compatibleDelimiter . 'EMAIL'] = $user['EMAIL'];
		$this->document[$prefix . $compatibleDelimiter . 'WORK_PHONE'] = $user['WORK_PHONE'];
		$this->document[$prefix . $compatibleDelimiter . 'PERSONAL_MOBILE'] = $user['PERSONAL_MOBILE'];

		unset($user['EMAIL'], $user['WORK_PHONE'], $user['PERSONAL_MOBILE']);

		foreach ($user as $id => $value)
		{
			$this->document[$prefix . '.' . $id] = $value;
		}

		$this->document[$prefix . '_PRINTABLE'] = \CUser::FormatName(
			\CSite::GetNameFormat(false),
			[
				'LOGIN' => $user['LOGIN'],
				'NAME' => $user['NAME'],
				'LAST_NAME' => $user['LAST_NAME'],
				'SECOND_NAME' => $user['SECOND_NAME'],
			],
			true,
			false
		);
	}

	protected function loadProductValues(): void
	{
		$productRows = Crm\ProductRowTable::getList([
			'select' => ['ID', 'PRODUCT_ID', 'CP_PRODUCT_NAME', 'SUM_ACCOUNT'],
			'filter' => [
				'=OWNER_TYPE' => \CCrmOwnerTypeAbbr::ResolveByTypeID($this->typeId),
				'=OWNER_ID' => $this->id,
			],
			'order' => ['SORT' => 'ASC'],
		])->fetchAll();

		$this->document['PRODUCT_IDS'] = array_column($productRows, 'ID');

		$catalogProductIds = array_column($productRows, 'PRODUCT_ID');
		Collection::normalizeArrayValuesByInt($catalogProductIds, false);
		$this->document['PRODUCT_IDS_CATALOG'] = $catalogProductIds;

		$this->document['PRODUCT_IDS_PRINTABLE'] = '';

		if (!empty($productRows))
		{
			$this->document['PRODUCT_IDS_PRINTABLE'] = $this->getProductRowsPrintable($productRows);
		}
	}

	protected function getProductRowsPrintable(array $rows): string
	{
		$text = sprintf(
			'[table][tr][th]%s[/th][th]%s[/th][/tr]',
			Loc::getMessage('CRM_DOCUMENT_FIELD_PRODUCT_NAME'),
			Loc::getMessage('CRM_DOCUMENT_FIELD_PRODUCT_SUM')
		);

		$currencyId = \CCrmCurrency::GetAccountCurrencyID();

		foreach ($rows as $row)
		{
			$text .= sprintf(
				'[tr][td]%s[/td][td]%s[/td][/tr]',
				$row['CP_PRODUCT_NAME'],
				html_entity_decode(\CCrmCurrency::MoneyToString($row['SUM_ACCOUNT'], $currencyId))
			);
		}

		return $text . '[/table]';
	}

	protected function loadCreatedByPrintable(): void
	{
		if (isset($this->document['CREATED_BY_ID']))
		{
			$this->document['CREATED_BY_PRINTABLE'] = \CUser::FormatName(
				\CSite::GetNameFormat(false),
				[
					'LOGIN' => $this->document['CREATED_BY_LOGIN'] ?? '',
					'NAME' => $this->document['CREATED_BY_NAME'] ?? '',
					'LAST_NAME' => $this->document['CREATED_BY_LAST_NAME'] ?? '',
					'SECOND_NAME' => $this->document['CREATED_BY_SECOND_NAME'] ?? '',
				],
				true,
				false
			);
		}
	}

	protected function loadUserFieldValues(): void
	{
		$userFields = $this->findUserFields($this->select);
		$userFields = $this->normalizeUserFields($userFields);
		$defaultValue = \Bitrix\Main\ModuleManager::isModuleInstalled('bitrix24') ? 'Y' : 'N';
		$selectEnabled = \Bitrix\Main\Config\Option::get('bizproc', 'enable_getdocument_select', $defaultValue) === 'Y';

		if (empty($userFields) && $selectEnabled)
		{
			//return;
		}

		$entity = \CCrmOwnerType::ResolveUserFieldEntityID($this->typeId);
		$userFieldsList = Application::getUserTypeManager()->getUserFields($entity, $this->id, selectFields: $userFields);

		if (is_array($userFieldsList))
		{
			foreach ($userFieldsList as $userFieldName => $userFieldParams)
			{
				$fieldTypeID = isset($userFieldParams['USER_TYPE']) ? $userFieldParams['USER_TYPE']['USER_TYPE_ID'] : '';
				$isFieldMultiple = isset($userFieldParams['MULTIPLE']) && $userFieldParams['MULTIPLE'] === 'Y';
				$fieldSettings = $userFieldParams['SETTINGS'] ?? [];

				if (isset($this->document[$userFieldName]))
				{
					$fieldValue = $this->document[$userFieldName];
				}
				elseif (array_key_exists('VALUE', $userFieldParams))
				{
					$fieldValue = $userFieldParams['VALUE'];
				}
				elseif (isset($fieldSettings['DEFAULT_VALUE']))
				{
					if (is_array($fieldSettings['DEFAULT_VALUE']))
					{
						$fieldValue = $fieldSettings['DEFAULT_VALUE']['VALUE'] ?? '';
					}
					else
					{
						$fieldValue = $fieldSettings['DEFAULT_VALUE'];
					}
				}
				else
				{
					$this->document[$userFieldName] = $this->document[$userFieldName . '_PRINTABLE'] = '';
					continue;
				}

				$this->document[$userFieldName] ??= $fieldValue;

				if ($fieldTypeID == 'employee')
				{
					if (!$isFieldMultiple)
					{
						$this->document[$userFieldName] =
							$this->document[$userFieldName] > 0
								? 'user_' . $fieldValue
								: null
						;
					}
					elseif (is_array($fieldValue))
					{
						$this->document[$userFieldName] = [];
						foreach ($fieldValue as $value)
						{
							$this->document[$userFieldName][] =
								$this->document[$userFieldName] > 0
									? 'user_' . $value
									: null
							;
						}
					}
				}
				elseif ($fieldTypeID == 'crm')
				{
					$defaultTypeName = '';
					foreach ($fieldSettings as $typeName => $flag)
					{
						if ($flag === 'Y')
						{
							$defaultTypeName = $typeName;
							break;
						}
					}

					if (!$isFieldMultiple && !is_array($fieldValue))
					{
						$this->document[$userFieldName . '_PRINTABLE'] = \CCrmDocument::prepareCrmUserTypeValueView($fieldValue, $defaultTypeName);
					}
					elseif (is_array($fieldValue))
					{
						$views = [];
						foreach ($fieldValue as $value)
						{
							$views[] = \CCrmDocument::prepareCrmUserTypeValueView($value, $defaultTypeName);
						}

						$this->document[$userFieldName . '_PRINTABLE'] = $isFieldMultiple ? $views : implode(', ', $views);

					}
				}
				elseif ($fieldTypeID == 'enumeration')
				{
					$this->document[$userFieldName] = $fieldValue;
					\CCrmDocument::externalizeEnumerationField($this->document, $userFieldName);
				}
				elseif ($fieldTypeID === 'boolean')
				{
					$this->document[$userFieldName] = \CBPHelper::getBool($fieldValue) ? 'Y' : 'N';
					$this->document[$userFieldName . '_PRINTABLE'] = GetMessage($this->document[$userFieldName] === 'Y' ? 'MAIN_YES' : 'MAIN_NO');
				}
				elseif ($fieldTypeID === 'resourcebooking')
				{
					self::prepareResourceBookingField($this->document, $userFieldName);
				}
				elseif ($fieldTypeID === 'file')
				{
					$this->document[$userFieldName] = $fieldValue > 0 ? $fieldValue : null;
				}
				elseif ($fieldTypeID === 'iblock_element' || $fieldTypeID === 'iblock_section')
				{
					$this->document[$userFieldName] = $fieldValue > 0 ? $fieldValue : null;
				}
				elseif (!isset($this->document[$userFieldName]))
				{
					$this->document[$userFieldName] = $fieldValue;
				}
			}
		}
	}

	protected function findUserFields(array $fields): ?array
	{
		$userFields = array_filter($fields, static function($field)
		{
			return strpos($field, 'UF_') === 0;
		});

		if (count($userFields) === 0)
		{
			return null;
		}

		return $userFields;
	}

	protected function normalizeUserFields(?array $fields): ?array
	{
		if (!$fields)
		{
			return null;
		}

		return array_values(
			array_unique(
				array_map(static function ($item)
				{
					$fieldName = explode('.', $item)[0];

					if (mb_strtoupper(mb_substr($fieldName, -10)) === '_PRINTABLE')
					{
						$fieldName = mb_substr($fieldName, 0, -10);
					}

					if (mb_strtoupper(mb_substr($fieldName, -7)) === '_XML_ID')
					{
						$fieldName = mb_substr($fieldName, 0, -7);
					}

					return $fieldName;
				}, $fields)
			)
		);
	}

	private static function prepareResourceBookingField(array &$document, $fieldId): void
	{
		if (empty($document[$fieldId]) || !\Bitrix\Main\Loader::includeModule('calendar'))
		{
			return;
		}

		$resourceList = \Bitrix\Calendar\UserField\ResourceBooking::getResourceEntriesList((array)$document[$fieldId]);

		if ($resourceList)
		{
			$dateFrom = $resourceList['DATE_FROM'];
			$dateTo = $resourceList['DATE_TO'];

			if (!\CTimeZone::Enabled())
			{
				$userOffset = \CCalendar::getOffset(\CCalendar::getCurUserId());

				$dateFrom = DateTime::createFromTimestamp(
					\CCalendar::timestamp($resourceList['DATE_FROM']) - $userOffset
				);
				$dateTo = DateTime::createFromTimestamp(
					\CCalendar::timestamp($resourceList['DATE_TO']) - $userOffset
				);
			}

			$document[$fieldId . '.SERVICE_NAME'] = $resourceList['SERVICE_NAME'];
			$document[$fieldId . '.DATE_FROM'] = (string)$dateFrom;
			$document[$fieldId . '.DATE_TO'] = (string)$dateTo;
			$users = [];

			foreach ($resourceList['ENTRIES'] as $entry)
			{
				if ($entry['TYPE'] === 'user')
				{
					$users[] = 'user_' . $entry['RESOURCE_ID'];
				}
			}
			$document[$fieldId . '.USERS'] = $users;
		}
	}

	protected function addContactCompanyFields()
	{
		$this->select = array_merge($this->select, ['CONTACT_ID', 'COMPANY_ID']);
	}

	protected function loadFmValues(): void
	{
		$multiFields = $this->getDocumentFieldMulti();
		foreach ($multiFields as $ar)
		{
			if (!isset($this->document[$ar['TYPE_ID']]))
			{
				$this->document[$ar['TYPE_ID']] = [];
			}
			$this->document[$ar['TYPE_ID']]['n0' . $ar['ID']] = [
				'VALUE' => $ar['VALUE'],
				'VALUE_TYPE' => $ar['VALUE_TYPE']
			];

			if (!isset($this->document[$ar['TYPE_ID'] . "_" . $ar['VALUE_TYPE']]))
			{
				$this->document[$ar['TYPE_ID'] . "_" . $ar['VALUE_TYPE']] = [];
			}
			$this->document[$ar['TYPE_ID'] . "_" . $ar['VALUE_TYPE']][] = $ar['VALUE'];

			if (!isset($this->document[$ar['TYPE_ID'] . "_" . $ar['VALUE_TYPE'] . "_PRINTABLE"]))
			{
				$this->document[$ar['TYPE_ID'] . "_" . $ar['VALUE_TYPE'] . "_PRINTABLE"] = "";
			}
			$this->document[$ar['TYPE_ID'] . "_" . $ar['VALUE_TYPE'] . "_PRINTABLE"] .=
				($this->document[$ar['TYPE_ID'] . "_" . $ar['VALUE_TYPE'] . "_PRINTABLE"] ? ", " : "") . $ar['VALUE']
			;

			if (!isset($this->document[$ar['TYPE_ID'] . "_PRINTABLE"]))
			{
				$this->document[$ar['TYPE_ID'] . "_PRINTABLE"] = "";
			}
			$this->document[$ar['TYPE_ID'] . "_PRINTABLE"] .=
				($this->document[$ar['TYPE_ID'] . "_PRINTABLE"] ? ", " : "") . $ar['VALUE']
			;
		}

		if (!empty($multiFields))
		{
			$multiFieldTypes = \CCrmFieldMulti::GetEntityTypeList();
			foreach ($multiFieldTypes as $typeId => $fields)
			{
				if (!isset($this->document[$typeId]))
				{
					$this->document[$typeId] = [];
				}

				$printableFieldName = $typeId . '_PRINTABLE';
				if (!isset($this->document[$printableFieldName]))
				{
					$this->document[$printableFieldName] = '';
				}

				foreach ($fields as $valueType => $valueName)
				{
					$fieldName = $typeId . '_' . $valueType;
					if (!isset($this->document[$fieldName]))
					{
						$this->document[$fieldName] = [''];
					}

					$printableFieldName = $fieldName . '_PRINTABLE';
					if (!isset($this->document[$printableFieldName]))
					{
						$this->document[$printableFieldName] = '';
					}
				}
			}
		}
	}

	protected function loadObserverValues(): void
	{
		$ids = [];
		$observerIds = Crm\Observer\ObserverManager::getEntityObserverIDs(
			$this->typeId,
			$this->id
		);
		if ($observerIds)
		{
			foreach ($observerIds as $id)
			{
				$ids[] = 'user_' . $id;
			}
		}
		$this->document['OBSERVER_IDS'] = $ids;
	}

	private function getDocumentFieldMulti(): array
	{
		$entityType = \CCrmOwnerType::ResolveName($this->typeId);
		$entityId = $this->id;

		$fields = [];
		$entities = [[$entityType, $entityId]];

		if (
			$entityType === \CCrmOwnerType::LeadName
			&& \CCrmLead::ResolveCustomerType($this->document) === \Bitrix\Crm\CustomerType::RETURNING
		)
		{
			$entities = [];
			if ($this->document['CONTACT_ID'] > 0)
			{
				$entities[] = [\CCrmOwnerType::ContactName, $this->document['CONTACT_ID']];
			}
			if ($this->document['COMPANY_ID'] > 0)
			{
				$entities[] = [\CCrmOwnerType::CompanyName, $this->document['COMPANY_ID']];
			}
			if (!$entities)
			{
				$entities[] = [$entityType, $entityId];
			}
		}

		foreach ($entities as [$type, $id])
		{
			$res = \CCrmFieldMulti::GetList(
				['ID' => 'asc'],
				['=ENTITY_ID' => $type, 'ELEMENT_ID' => $id]
			);
			while ($ar = $res->Fetch())
			{
				$fields[] = $ar;
			}
		}

		return $fields;
	}

	protected function loadFormValues(): void
	{
		Crm\WebForm\Internals\BPDocument::fill(
			$this->typeId,
			$this->id,
			$this->document
		);
	}

	protected function loadCommunicationValues(): void
	{
		$callId = Crm\Activity\Provider\Call::getId();
		$emailId = Crm\Activity\Provider\Email::getId();
		$olId = Crm\Activity\Provider\OpenLine::getId();
		$webFormId = Crm\Activity\Provider\WebForm::getId();

		$callDate = $emailDate = $olDate = $webFormDate = null;

		$ormRes = Crm\ActivityTable::getList([
			'select' => ['END_TIME', 'PROVIDER_ID'],
			'filter' => [
				'=COMPLETED' => 'Y',
				'@PROVIDER_ID' => [$callId, $emailId, $olId, $webFormId],
				'=BINDINGS.OWNER_TYPE_ID' => $this->typeId,
				'=BINDINGS.OWNER_ID' => $this->id,
			],
			'order' => ['END_TIME' => 'DESC'],
		]);

		while ($row = $ormRes->fetch())
		{
			if ($callDate === null)
			{
				if ($row['PROVIDER_ID'] === $callId)
				{
					$callDate = $row['END_TIME'];
				}
			}
			if ($emailDate === null)
			{
				if ($row['PROVIDER_ID'] === $emailId)
				{
					$emailDate = $row['END_TIME'];
				}
			}
			if ($olDate === null)
			{
				if ($row['PROVIDER_ID'] === $olId)
				{
					$olDate = $row['END_TIME'];
				}
			}
			if ($webFormDate === null)
			{
				if ($row['PROVIDER_ID'] === $webFormId)
				{
					$webFormDate = $row['END_TIME'];
				}
			}

			if ($callDate !== null && $emailDate !== null && $olDate !== null && $webFormDate !== null)
			{
				break;
			}
		}

		$this->document['COMMUNICATIONS.LAST_CALL_DATE'] = (string)$callDate;
		$this->document['COMMUNICATIONS.LAST_EMAIL_DATE'] = (string)$emailDate;
		$this->document['COMMUNICATIONS.LAST_OL_DATE'] = (string)$olDate;
		$this->document['COMMUNICATIONS.LAST_FORM_DATE'] = (string)$webFormDate;
	}

	protected function loadBadgeValues(): void
	{
		$row = BadgeTable::query()
			->setSelect(['TYPE', 'VALUE'])
			->where('ENTITY_TYPE_ID', $this->typeId)
			->where('ENTITY_ID', $this->id)
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->exec()
			->fetch()
		;

		$this->document['BADGE.NAME'] = '';
		$this->document['BADGE.VALUE'] = '';

		if ($row)
		{
			try
			{
				$badge = Container::getInstance()->getBadge($row['TYPE'], $row['VALUE']);
			}
			catch (\Throwable $e)
			{
				return;
			}

			foreach($badge->getValuesMap() as $value)
			{
				if ($value->getValue() === $badge->getValue())
				{
					$textValue = $value->getTextValue();
				}
			}

			$this->document['BADGE.NAME'] = $badge->getFieldName();
			$this->document['BADGE.VALUE'] = $textValue ?? '';
		}
	}

	protected function loadAddressValues(): void
	{
		$settings = Crm\EntityRequisite::getSingleInstance()->loadSettings($this->typeId, $this->id);

		$filter = [
			'=ENTITY_TYPE_ID' => $this->typeId,
			'=ENTITY_ID' => $this->id,
		];

		if (array_key_exists('REQUISITE_ID_SELECTED', $settings))
		{
			$filter['=ID'] = $settings['REQUISITE_ID_SELECTED'];
		}

		$requisiteId = Crm\EntityRequisite::getSingleInstance()->getList([
			'select' => ['ID'],
			'filter' => $filter,
			'order' => [
				'SORT' => 'ASC',
				'ID' => 'ASC',
			],
		])->fetch();

		if ($requisiteId === false)
		{
			return;
		}

		$addressFields = Crm\EntityRequisite::getAddresses($requisiteId['ID']);

		$primaryAddressFields = current($addressFields);
		foreach ($addressFields as $addressTypeId => $addressTypeFields)
		{
			if ($this->typeId === \CCrmOwnerType::Company && $addressTypeId === Crm\EntityAddressType::Registered)
			{
				continue;
			}
			if (!\CBPHelper::isEmptyValue($addressTypeFields))
			{
				$primaryAddressFields = $addressTypeFields;
				break;
			}
		}

		$registeredAddressFields = $addressFields[Crm\EntityAddressType::Registered];

		$primaryAddressFields = [
			'ADDRESS' => $primaryAddressFields['ADDRESS_1'],
			'ADDRESS_2' => $primaryAddressFields['ADDRESS_2'],
			'ADDRESS_CITY' => $primaryAddressFields['CITY'],
			'ADDRESS_POSTAL_CODE' => $primaryAddressFields['POSTAL_CODE'],
			'ADDRESS_REGION' => $primaryAddressFields['REGION'],
			'ADDRESS_PROVINCE' => $primaryAddressFields['PROVINCE'],
			'ADDRESS_COUNTRY' => $primaryAddressFields['COUNTRY'],
			'ADDRESS_COUNTRY_CODE' => $primaryAddressFields['COUNTRY_CODE'],
			'ADDRESS_LOC_ADDR_ID' => $primaryAddressFields['LOC_ADDR_ID'],
			'ADDRESS_LOC_ADDR' => $primaryAddressFields['LOC_ADDR'],
		];

		$registeredAddressFields = [
			'REG_ADDRESS' => $registeredAddressFields['ADDRESS_1'],
			'ADDRESS_LEGAL' => $registeredAddressFields['ADDRESS_1'],
			'REG_ADDRESS_2' => $registeredAddressFields['ADDRESS_2'],
			'REG_ADDRESS_CITY' => $registeredAddressFields['CITY'],
			'REG_ADDRESS_POSTAL_CODE' => $registeredAddressFields['POSTAL_CODE'],
			'REG_ADDRESS_REGION' => $registeredAddressFields['REGION'],
			'REG_ADDRESS_PROVINCE' => $registeredAddressFields['PROVINCE'],
			'REG_ADDRESS_COUNTRY' => $registeredAddressFields['COUNTRY'],
			'REG_ADDRESS_COUNTRY_CODE' => $registeredAddressFields['COUNTRY_CODE'],
			'REG_ADDRESS_LOC_ADDR_ID' => $registeredAddressFields['LOC_ADDR_ID'],
			'REG_ADDRESS_LOC_ADDR' => $registeredAddressFields['LOC_ADDR'],
		];

		$entityAddressFields = [$primaryAddressFields];
		if ($this->typeId === \CCrmOwnerType::Company)
		{
			$entityAddressFields[] = $registeredAddressFields;
		}
		foreach ($entityAddressFields as $addressTypeFields)
		{
			if (\CBPHelper::isEmptyValue(array_intersect_key($this->document, $addressTypeFields)))
			{
				$this->document = array_merge($this->document, $addressTypeFields);
			}
		}
	}

	protected function loadTrackingValues(): void
	{
		$trace = Crm\Tracking\EntityTrace::getActualTrace($this->typeId, $this->id);

		// Legacy types of the ORM row: the source ID as a string, null for a cleared source; int 0 without a trace.
		// The actual trace has the source cast to int, so a zero is read again to tell NULL from the default 0.
		if ($trace === null)
		{
			$sourceId = 0;
		}
		elseif ($trace['SOURCE_ID'] > 0)
		{
			$sourceId = (string)$trace['SOURCE_ID'];
		}
		else
		{
			$row = Crm\Tracking\Internals\TraceTable::getRow([
				'select' => ['SOURCE_ID'],
				'filter' => ['=ID' => $trace['ID']],
			]);
			$sourceId = ($row === null || $row['SOURCE_ID'] === null) ? null : (string)$row['SOURCE_ID'];
		}

		$this->document['TRACKING_SOURCE_ID'] = $sourceId;
	}

	/**
	 * @param string[] $fieldIds TRACKING.* codes.
	 */
	protected function loadTrackingFieldValues(array $fieldIds): void
	{
		$this->document += TrackingFields::load($this->typeId, $this->id, $fieldIds);
	}

	/**
	 * The fields of the trace are read together on the first access to one of them; the path is read only when
	 * it is the field asked for.
	 *
	 * @return string[]
	 */
	private function getLazyTrackingFieldIds(string $fieldId): array
	{
		$knownFieldIds = array_keys(TrackingFields::getFields());
		if ($fieldId === self::TRACKING_PATH_FIELD_ID || !in_array($fieldId, $knownFieldIds, true))
		{
			return [$fieldId];
		}

		return array_values(array_diff(
			$knownFieldIds,
			[self::TRACKING_PATH_FIELD_ID],
			array_keys($this->document),
		));
	}

	protected function loadTimeCreateValues(): void
	{
		$culture = Application::getInstance()->getContext()->getCulture();

		$dateCreate = $this->document['DATE_CREATE'];
		$isCorrectDate = isset($dateCreate) && is_string($dateCreate) && DateTime::isCorrect($dateCreate);
		if ($isCorrectDate && $culture)
		{
			$dateCreateObject = new DateTime($dateCreate);
			$this->document['TIME_CREATE'] = $dateCreateObject->format($culture->getShortTimeFormat());
		}
	}

	protected function appendDefaultUserPrefixes(): void
	{
		$fieldList = [
			'CREATED_BY',
			'CREATED_BY_ID',
			'MODIFY_BY',
			'MODIFY_BY_ID',
			'ASSIGNED_BY',
			'ASSIGNED_BY_ID',
			'RESPONSIBLE_ID',
		];
		foreach ($fieldList as $field)
		{
			if (isset($this->document[$field]))
			{
				$this->document[$field] = $this->document[$field] > 0 ? 'user_' . $this->document[$field] : null;
			}
		}
	}

	protected function normalizeEntityBindings(array $fields): void
	{
		foreach ($fields as $field)
		{
			if (array_key_exists($field, $this->document) && $this->document[$field] <= 0)
			{
				$this->document[$field] = null;
			}
		}
	}

	protected function extractFieldsByPrefix(string $prefix): array
	{
		$matchedFields = [];
		foreach ($this->select as $fieldId)
		{
			if (str_starts_with($fieldId, $prefix))
			{
				$matchedFields[] = substr($fieldId, strlen($prefix));
			}
		}

		return $matchedFields;
	}

	protected function addSelectField(array $entityFields, string $field)
	{
		if ($entityFields && $field)
		{
			$this->select = array_merge($this->select, [$field]);
		}
	}

	protected function loadContactValues(array &$document, &$contactDocument, array $fields): void
	{
		if (!isset($document['CONTACT_ID']) || !$document['CONTACT_ID'])
		{
			return;
		}

		if ($contactDocument === null)
		{
			$contactDocument = \CCrmDocumentContact::getDocument(
				'CONTACT_' . $document['CONTACT_ID'],
				null,
				$fields
			);
		}

		if ($contactDocument)
		{
			foreach ($fields as $field)
			{
				$document['CONTACT.' . $field] = $contactDocument[$field] ?? null;
			}
		}
	}

	protected function loadCompanyValues(array &$document, &$companyDocument, array $fields): void
	{
		if (!isset($document['COMPANY_ID']) || !$document['COMPANY_ID'])
		{
			return;
		}

		if ($companyDocument === null)
		{
			$companyDocument = \CCrmDocumentCompany::getDocument(
				'COMPANY_' . $document['COMPANY_ID'],
				null,
				$fields
			);
		}

		if ($companyDocument)
		{
			foreach ($fields as $field)
			{
				$document['COMPANY.' . $field] = $companyDocument[$field] ?? null;
			}
		}
	}

	protected function loadCommonFields(array $commonFields): void
	{
		$handlers = [
			'OBSERVER_IDS' => fn() => $this->loadObserverValues(),
			'CRM_ID' => fn() => $this->loadCrmId(),
			'URL' => fn() => $this->loadUrl(),
			'URL_BB' => fn() => $this->loadUrlBB(),
			'CREATED_BY' => fn() => $this->loadCreatedByPrintable(),
			'CREATED_BY_PRINTABLE' => fn() => $this->loadCreatedByPrintable(),
			'TIME_CREATE' => fn() => $this->loadTimeCreateValues(),
			'TRACKING_SOURCE_ID' => fn() => $this->loadTrackingValues(),
		];

		$trackingFieldIds = array_values(array_filter(
			$commonFields,
			static fn(string $field): bool => TrackingFields::isTrackingField($field),
		));
		if (!empty($trackingFieldIds))
		{
			$this->loadTrackingFieldValues($trackingFieldIds);
		}

		foreach ($commonFields as $field)
		{
			if (isset($handlers[$field]))
			{
				$handlers[$field]();
			}

			if (str_starts_with($field, 'PRODUCT_IDS'))
			{
				$this->loadProductValues();
			}
		}
	}

	protected function filterCommonFields(): array
	{
		return array_filter($this->select, static function(mixed $field)
		{
			if (!is_string($field))
			{
				return false;
			}

			return str_starts_with($field, 'OBSERVER_IDS')
				|| str_starts_with($field, 'CRM_ID')
				|| str_starts_with($field, 'URL')
				|| str_starts_with($field, 'URL_BB')
				|| str_starts_with($field, 'TIME_CREATE')
				|| str_starts_with($field, 'TRACKING_SOURCE_ID')
				|| str_starts_with($field, 'ASSIGNED_BY_PRINTABLE')
				|| str_starts_with($field, 'PRODUCT_IDS')
				|| str_starts_with($field, 'FORMS.')
				|| str_starts_with($field, 'COMMUNICATIONS.')
				|| str_starts_with($field, 'BADGE.')
				|| TrackingFields::isTrackingField($field)
			;
		});
	}

	protected function loadCrmId()
	{
		$this->document['CRM_ID'] = \CCrmOwnerTypeAbbr::ResolveByTypeID($this->typeId) . '_' . $this->id;
	}

	protected function loadUrl()
	{
		/** @var \CCrmDocument $entity */
		[, $entity, $documentId] = \CCrmBizProcHelper::ResolveDocumentId($this->typeId, $this->id);
		$this->document['URL'] = call_user_func([$entity, 'GetDocumentAdminPage'], $documentId);
	}

	/** The caption a workflow keeps and sends on: built for nobody in particular, so it is whole. */
	private function wholeCaption(): string
	{
		if ($this->typeId === \CCrmOwnerType::Deal)
		{
			return (string)\Bitrix\Crm\V2\Internal\Service\SystemField\LegacyRowConcealment::forNoReader(
				fn () => \CCrmDocumentDeal::getDocumentName('DEAL_' . $this->id),
			);
		}

		return (string)\Bitrix\Crm\V2\Internal\Service\SystemField\LegacyRowConcealment::forNoReader(
			fn () => \CCrmOwnerType::GetCaption($this->typeId, $this->id, false),
		);
	}

	protected function loadUrlBB()
	{
		$url = $this['URL'];
		$title = $this->wholeCaption();
		$this->document['URL_BB'] = sprintf(
			'[url=%s]%s[/url]',
			$url,
			$title
		);
	}

	protected function prepareFieldGroups(): void
	{
		$this->fieldGroups = [
			'form' => $this->extractFieldsByPrefix('FORMS.'),
			'communication' => $this->extractFieldsByPrefix('COMMUNICATIONS.'),
			'badge' => $this->extractFieldsByPrefix('BADGE.'),
			'assigned' => $this->extractFieldsByPrefix('ASSIGNED_BY'),
			'created' => $this->extractFieldsByPrefix('CREATED_BY'),
			'common' => $this->filterCommonFields(),
		];

		$this->processFieldDependencies();
		$this->select = array_diff($this->select, $this->fieldGroups['common']);
	}

	/**
	 * Removes non-existent fields from select to prevent SQL errors
	 *
	 * @return void
	 */
	protected function normalizeSelectFields(): void
	{
		if ($this->select === ['*'] || empty($this->select))
		{
			return;
		}

		$factory = Crm\Service\Container::getInstance()->getFactory($this->typeId);
		if ($factory)
		{
			$normalizedSelect = [];

			foreach ($this->select as $field)
			{
				if ($field === '*' || $factory->isFieldExists($field))
				{
					$normalizedSelect[] = $field;
				}
			}

			$this->select = $normalizedSelect;
		}
	}

	protected function processFieldDependencies(): void
	{
		$dependencies = [
			'TIME_CREATE' => 'DATE_CREATE',
		];

		foreach ($dependencies as $field => $requiredField)
		{
			$requiredField = (array)$requiredField;
			if (in_array($field, $this->fieldGroups['common'], true))
			{
				array_push($this->select, ...$requiredField);
			}
		}

		if (
			$this->extractFieldsByPrefix('ASSIGNED_BY')
			&& !in_array('ASSIGNED_BY_ID', $this->select, true)
		)
		{
			$this->select[] = 'ASSIGNED_BY_ID';
		}

		if (
			$this->extractFieldsByPrefix('STAGE_ID')
			&& !in_array('CATEGORY_ID', $this->select, true)
		)
		{
			$this->select[] = 'CATEGORY_ID';
		}

		if ($this->extractFieldsByPrefix('FULL_ADDRESS'))
		{
			$this->select = array_merge($this->select, [
				'ADDRESS',
				'ADDRESS_2',
				'ADDRESS_CITY',
				'ADDRESS_POSTAL_CODE',
				'ADDRESS_REGION',
				'ADDRESS_PROVINCE',
				'ADDRESS_COUNTRY',
				'ADDRESS_COUNTRY_CODE',
				'ADDRESS_LOC_ADDR_ID',
				'ADDRESS_LOC_ADDR',
			]);
		}

		$createdByFields = [
			'CREATED_BY_ID',
			'CREATED_BY_LOGIN',
			'CREATED_BY_NAME',
			'CREATED_BY_LAST_NAME',
			'CREATED_BY_SECOND_NAME',
		];

		if ($this->extractFieldsByPrefix('CREATED_BY'))
		{
			$missingFields = array_diff($createdByFields, $this->select);
			if (!empty($missingFields))
			{
				$this->select = array_merge($this->select, $missingFields);
			}
		}
	}
}
