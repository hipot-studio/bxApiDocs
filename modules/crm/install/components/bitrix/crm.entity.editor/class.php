<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED!==true)
{
	die();
}

use Bitrix\Bizproc\Controller\Workflow\Starter;
use Bitrix\Crm\Activity\LastCommunication\LastCommunicationTimeFormatter;
use Bitrix\Crm\Attribute\FieldAttributeManager;
use Bitrix\Crm\Component\EntityDetails\CardView\ViewKey;
use Bitrix\Crm\Entity\EntityEditorConfigScope;
use Bitrix\Crm\EntityForm\ScopeAccess;
use Bitrix\Crm\FieldContext\ContextManager;
use Bitrix\Crm\FieldContext\Repository;
use Bitrix\Crm\Integration\HumanResources\HumanResources;
use Bitrix\Crm\Integration\PullManager;
use Bitrix\Crm\Integration\Rest\AppPlacement;
use Bitrix\Crm\Integration\UI\EntityEditor\MartaAIMarksRepository;
use Bitrix\Crm\Integration\UI\EntityEditor\UnavailableFieldsChecker;
use Bitrix\Crm\Integration\UI\EntitySelector\CountryProvider;
use Bitrix\Crm\Restriction\RestrictionManager;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\EditorAdapter\SchemeDecorator;
use Bitrix\Crm\Service\UserPermissions\ConfigurationCallSite;
use Bitrix\Crm\Service\UserPermissions\ConfigurationScope;
use Bitrix\Crm\V2\Internal\Service\Ai\FieldFillPolicyService;
use Bitrix\Crm\V2\Internal\Service\SystemField\EditorLayoutConcealment;
use Bitrix\Crm\V2\Internal\Service\SystemField\Feature\EditorSettingsFeatureFlags;
use Bitrix\Main;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UI\Spotlight;
use Bitrix\Rest\Api\UserFieldType;
use Bitrix\UI;
use Bitrix\Ui\EntityForm\Scope;
use Bitrix\UI\Form\EntityEditorConfiguration;

Loc::loadMessages(__FILE__);

if(!Bitrix\Main\Loader::includeModule('crm'))
{
	ShowError(Bitrix\Main\Localization\Loc::getMessage('CRM_MODULE_NOT_INSTALLED'));
	return;
}
if(!Bitrix\Main\Loader::includeModule('ui'))
{
	ShowError(Bitrix\Main\Localization\Loc::getMessage('UI_MODULE_NOT_INSTALLED'));
	return;
}

CBitrixComponent::includeComponentClass("bitrix:ui.form");

class CCrmEntityEditorComponent extends UIFormComponent
{
	/** @var int */
	protected $entityTypeID = 0;

	/** @var int|null */
	protected $categoryId;

	private ?EditorLayoutConcealment $layoutConcealment = null;

	private static function isAdminForEntity(mixed $entityTypeID, ?int $categoryId): bool
	{
		if (is_numeric($entityTypeID))
		{
			return Container::getInstance()->getUserPermissions()->isAdminForEntity((int)$entityTypeID, $categoryId);
		}

		return false;
	}

	private static function canManageCommonViews(mixed $entityTypeID, ?int $categoryId): bool
	{
		if (is_numeric($entityTypeID))
		{
			return Container::getInstance()->getUserPermissions()->configuration()->canManageCommonViews(
				ConfigurationCallSite::EntityEditorComponent,
				ConfigurationScope::ofEntityType((int)$entityTypeID, $categoryId),
			);
		}

		return false;
	}

	protected function emitOnUIFormInitializeEvent(): void
	{
		$event = new Main\Event('crm', 'onCrmEntityEditorInitialize', ['TEMPLATE' => $this->getTemplateName()]);
		$event->send();
	}

	protected function getDefaultParameters(): array
	{
		return array_merge(
			parent::getDefaultParameters(),
			[
				'GUID' =>'entity_editor',
				'ENABLE_PAGE_TITLE_CONTROLS' => true,
				'ENABLE_PAGE_TITLE_CONTROLS_VIA_TOOLBAR' => false,
				'ENABLE_PAGE_TITLE_EDIT' => false,
				'ENABLE_PAGE_TITLE_COPY_URL' => true,
				'ENABLE_COMMUNICATION_CONTROLS' => true,
				'ENABLE_REQUIRED_FIELDS_INJECTION' => true,
				'ENABLE_AVAILABLE_FIELDS_INJECTION' => false,
				'ENABLE_EXTERNAL_LAYOUT_RESOLVERS' => false,
				'SHOW_EMPTY_FIELDS' => false,
				'ENTITY_TYPE_ID' => CCrmOwnerType::Undefined,
				'DUPLICATE_CONTROL' => [],
				'USER_FIELD_PREFIX' => 'CRM',
				'ENTITY_TYPE_TITLE' => '',
				'ADDITIONAL_FIELDS_DATA' => [],
				'CUSTOM_TOOL_PANEL_BUTTONS' => [],
				'TOOL_PANEL_BUTTONS_ORDER' => [
					'VIEW' => [],
					'EDIT' => [
						UI\EntityEditor\Action::DEFAULT_ACTION_BUTTON_ID,
						UI\EntityEditor\Action::CANCEL_ACTION_BUTTON_ID,
					],
				],
			]
		);
	}

	protected function getConfigurationCategoryName(): string
	{
		return \Bitrix\Crm\Entity\EntityEditorConfig::CATEGORY_NAME;
	}

	protected function getConfigurationOptionCategoryName(): string
	{
		return $this->getConfigurationCategoryName();
	}

	protected function getFieldsInfo(array $entityFields, array $entityData): array
	{
		$availableFields = [];
		$requiredFields = array();
		$hasEmptyRequiredFields = false;
		$hasBBCodeFields = false;
		$htmlFieldNames = [];
		$bbFieldNames = [];
		foreach($this->arResult['ENTITY_FIELDS'] as $index => $field)
		{
			$name = $field['name'] ?? '';
			if($name === '')
			{
				continue;
			}

			$typeName = $field['type'] ?? '';
			if($typeName === 'html')
			{
				$htmlFieldNames[] = $name;
			}
			if ($typeName === 'bb')
			{
				$bbFieldNames[] = $name;
			}

			if ($typeName === 'bbcode')
			{
				$hasBBCodeFields = true;
			}

			if ($name === 'LINK' && $typeName === 'multifield')
			{
				continue;
			}

			$availableFields[$name] = $field;
			if(
				(isset($field['required']) && $field['required'] === true)
				||
				(
					isset($field['data'])
					&& is_array($field['data'])
					&& isset($field['data']['isRequiredByAttribute'])
					&& $field['data']['isRequiredByAttribute']
				)
			)
			{
				$requiredFields[$name] = $field;

				if($hasEmptyRequiredFields)
				{
					continue;
				}

				//HACK: Skip if user field of type Boolean. Absence of value is treated as equivalent to FALSE.
				$fieldType = $field['type'] ?? '';
				if ($fieldType === 'userField')
				{
					$fieldInfo = $field['data']['fieldInfo'] ?? [];

					if(isset($fieldInfo['USER_TYPE_ID']) && $fieldInfo['USER_TYPE_ID'] === 'boolean')
					{
						continue;
					}
				}
				else if (isset($this->arResult['ENTITY_DATA']['EMPTY_REQUIRED_SYSTEM_FIELD_MAP'][$name]))
				{
					$hasEmptyRequiredFields = true;
					continue;
				}

				if (
					isset($this->arResult['ENTITY_DATA'][$name])
					&& is_array($this->arResult['ENTITY_DATA'][$name])
					&& isset($this->arResult['ENTITY_DATA'][$name]['IS_EMPTY'])
					&& $this->arResult['ENTITY_DATA'][$name]['IS_EMPTY']
				)
				{
					$hasEmptyRequiredFields = true;
				}
			}
		}

		return [
			'available' => $availableFields,
			'required' => $requiredFields,
			'hasEmptyRequiredFields' => $hasEmptyRequiredFields,
			'hasBBCodeFields' => $hasBBCodeFields,
			'html' => $htmlFieldNames,
			'bb' => $bbFieldNames,
		];
	}

	protected function processParamsConfig(
		array $config,
		bool $isForceDefaultSectionName,
		array $entityConfig = [],
	): array
	{
		[$config, $defaultConfig] = parent::processParamsConfig($config, $isForceDefaultSectionName, $entityConfig);
		$config = $this->applyReturningLeadSections($config, $entityConfig);

		return [$this->withoutClosedElements($config, (string)$this->configID), $defaultConfig];
	}

	private function applyReturningLeadSections(array $config, array $entityConfig): array
	{
		if (
			$this->entityTypeID !== CCrmOwnerType::Lead
			|| $this->configID !== 'returning_lead_details'
			|| !empty($this->arParams['~FORCE_DEFAULT_CONFIG'])
		)
		{
			return $config;
		}

		$sourceConfig = $this->getGeneralLeadConfiguration();
		if (is_array($sourceConfig))
		{
			$concealment = $this->layoutConcealment ??= new EditorLayoutConcealment();
			$fieldsInfo = $this->getFieldsInfo($this->arResult['ENTITY_FIELDS'], $this->arResult['ENTITY_DATA']);
			// Fields sealed in this layout still have their place in it: they must not move to an inherited section.
			$config = (new \Bitrix\Crm\Integration\UI\EntityEditor\ReturningLeadSections())->apply(
				$concealment->restore($config, (int)$this->entityTypeID, (string)$this->configID),
				$sourceConfig,
				$entityConfig,
				$fieldsInfo['available'],
			);
		}

		return $config;
	}

	protected function getGeneralLeadConfiguration(): ?array
	{
		$source = clone $this;
		$source->configID = 'lead_details';
		$source->arResult['SCOPE_PREFIX'] = 'lead_details';
		// Read the existing ordinary card with the editor's scope fallback and access checks.
		$source->arParams['ENTITY_ID'] = 1;
		[, $config] = $source->getSavedScopeAndConfiguration(
			$this->getConfiguration(),
			EntityEditorConfigScope::UNDEFINED,
			false,
		);

		return is_array($config) ? $config : null;
	}

	protected function processScheme(
		array $config,
		array $defaultConfig,
		string $configScope,
		array &$fieldsInfo
	): array
	{
		$availableFields = $fieldsInfo['available'];
		$requiredFields = $fieldsInfo['required'];

		$primaryColumnIndex = 0;
		$primarySectionIndex = 0;
		$serviceColumnIndex = -1;
		$serviceSectionIndex = -1;
		$additionalColumnIndex = -1;
		$additionalSectionIndex = -1;
		$scheme = [];
		foreach ($config as $j => $column)
		{
			$columnScheme = [];

			foreach ($column['elements'] as $i => $configItem)
			{
				$type = $configItem['type'] ?? '';

				if ($type !== self::SECTION_TYPE && $type !== self::INCLUDED_AREA_TYPE)
				{
					continue;
				}

				$sectionName = $configItem['name'] ?? '';
				if ($sectionName === static::SECTION_MAIN)
				{
					$primaryColumnIndex = $j;
					$primarySectionIndex = $i;
				}
				elseif ($sectionName === static::SECTION_REQUIRED)
				{
					$serviceColumnIndex = $j;
					$serviceSectionIndex = $i;
				}
				elseif ($sectionName === static::SECTION_ADDITIONAL)
				{
					$additionalColumnIndex = $j;
					$additionalSectionIndex = $i;
				}

				$concealedKey = [EditorLayoutConcealment::DATA_KEY => true];
				$defaultData = array_diff_key((array)($defaultConfig[$sectionName]['data'] ?? []), $concealedKey);
				if (!empty($defaultData))
				{
					$configItem['data'] = $defaultData
						+ array_intersect_key((array)($configItem['data'] ?? []), $concealedKey)
					;
				}

				$elements = isset($configItem['elements']) && is_array($configItem['elements'])
					? $configItem['elements'] : array();

				$schemeElements = array();
				foreach($elements as $configElement)
				{
					$name = $configElement['name'] ?? '';
					if ($name === '') {
						continue;
					}

					$schemeElement = $availableFields[$name] ?? [];
					$fieldType = $schemeElement['type'] ?? '';

					$title = '';
					if (!($configScope === EntityEditorConfigScope::COMMON && $fieldType === 'userField')) {
						$title = $configElement['title'] ?? null;
					}

					if ($title !== '') {
						if (isset($schemeElement['title'])) {
							$schemeElement['originalTitle'] = $schemeElement['title'];
						}
						$schemeElement['title'] = $title;
					}

					$optionFlags = isset($configElement['optionFlags']) ? (int)$configElement['optionFlags'] : 0;
					if ($optionFlags > 0) {
						$schemeElement['optionFlags'] = $optionFlags;
					}

					$schemeElement['options'] = (isset($configElement['options']) && is_array($configElement['options']))
						? $configElement['options']
						: [];

					// set default country
					if (
						empty($schemeElement['options'])
						&& in_array($name, ['PHONE', 'CLIENT', 'COMPANY', 'CONTACT', 'MYCOMPANY_ID'])
					)
					{
						$schemeElement['options'] = [
							'defaultCountry' => CountryProvider::getDefaultCountry()
						];
					}

					if ($name === 'OPPORTUNITY_WITH_CURRENCY')
					{
						$schemeElement = self::setOpportunityWithCurrencyDefaultOptions($schemeElement);
					}

					$schemeElements[] = $schemeElement;
					unset($availableFields[$name]);
					unset($requiredFields[$name]);
				}

				$columnScheme[] = array_merge($configItem, ['elements' => $schemeElements]);
			}

			$scheme[] = array_merge($column, ['elements' => $columnScheme]);
		}

		$hasEmptyRequiredFields = $fieldsInfo['hasEmptyRequiredFields'];

		//Add section 'Required Fields'
		if(!$this->arResult['READ_ONLY'])
		{
			//Force Edit mode if empty required fields are found.
			if($hasEmptyRequiredFields)
			{
				$this->arResult['INITIAL_MODE'] = 'edit';
			}

			if(!empty($requiredFields) && $this->arResult['ENABLE_REQUIRED_FIELDS_INJECTION'])
			{
				$schemeElements = array();
				if($serviceSectionIndex >= 0)
				{
					$configItem = $config[$serviceColumnIndex]['elements'][$serviceSectionIndex];
					if(isset($scheme[$serviceColumnIndex]['elements'][$serviceSectionIndex]['elements'])
						&& is_array($scheme[$serviceColumnIndex]['elements'][$serviceSectionIndex]['elements'])
					)
					{
						$schemeElements = $scheme[$serviceColumnIndex]['elements'][$serviceSectionIndex]['elements'];
					}
				}
				else
				{
					$configItem = array(
						'name' => 'required',
						'title' => Loc::getMessage('CRM_ENTITY_ED_REQUIRED_FIELD_SECTION'),
						'type' => 'section',
						'elements' => array()
					);

					$serviceSectionIndex = $primarySectionIndex + 1;
					$serviceColumnIndex = $primaryColumnIndex;
					array_splice(
						$config[$serviceColumnIndex]['elements'],
						$serviceSectionIndex,
						0,
						array($configItem)
					);

					array_splice(
						$scheme[$serviceColumnIndex]['elements'],
						$serviceSectionIndex,
						0,
						array(array_merge($configItem, array('elements' => array())))
					);
				}

				foreach($requiredFields as $fieldName => $fieldInfo)
				{
					$configItem['elements'][] = array('name' => $fieldName);
					$schemeElements[] = $fieldInfo;
				}

				$scheme[$serviceColumnIndex]['elements'][$serviceSectionIndex]['elements'] = $schemeElements;
			}
		}

		if(!empty($availableFields) && $this->arResult['ENABLE_AVAILABLE_FIELDS_INJECTION'])
		{
			$schemeElements = array();
			if($additionalSectionIndex >= 0)
			{
				$configItem = $config[$additionalColumnIndex]['elements'][$additionalSectionIndex];
				if(isset($scheme[$additionalColumnIndex]['elements'][$additionalSectionIndex]['elements'])
					&& is_array($scheme[$additionalColumnIndex]['elements'][$additionalSectionIndex]['elements'])
				)
				{
					$schemeElements = $scheme[$additionalColumnIndex]['elements'][$additionalSectionIndex]['elements'];
				}
			}
			else
			{
				$configItem = array(
					'name' => 'additional',
					'title' => Loc::getMessage('CRM_ENTITY_ED_ADDITIONAL_FIELD_SECTION'),
					'type' => 'section',
					'elements' => array()
				);

				if ($serviceSectionIndex >= 0)
				{
					$additionalColumnIndex = $serviceColumnIndex;
					$additionalSectionIndex = $serviceSectionIndex;
				}
				else
				{
					$additionalColumnIndex = $primaryColumnIndex;
					$additionalSectionIndex = $primarySectionIndex;
				}
				array_splice(
					$config[$additionalColumnIndex]['elements'],
					$additionalSectionIndex,
					0,
					array($configItem)
				);

				array_splice(
					$scheme[$additionalColumnIndex]['elements'],
					$additionalSectionIndex,
					0,
					array(array_merge($configItem, array('elements' => array())))
				);
			}

			foreach($availableFields as $fieldName => $fieldInfo)
			{
				if($fieldName === 'ID')
				{
					continue;
				}

				$configItem['elements'][] = array('name' => $fieldName);
				$schemeElements[] = $fieldInfo;
				unset($availableFields[$fieldName]);
			}

			$scheme[$additionalColumnIndex]['elements'][$additionalSectionIndex]['elements'] = $schemeElements;
		}

		$martaAiMarksRepository = MartaAIMarksRepository::fromEntity(
			Container::getInstance()->getContext()->getUserId(),
			$this->entityTypeID,
			$this->categoryId,
			$configScope,
			$this->arResult['USER_SCOPE_ID'] ?? null,
		);

		/** @var SchemeDecorator[] $schemeDecorators */
		$schemeDecorators = [
			new SchemeDecorator\MartaAI\ConfiguredField($martaAiMarksRepository),
			new SchemeDecorator\MartaAI\ConfiguredSection($martaAiMarksRepository),
		];

		foreach ($schemeDecorators as $decorator)
		{
			$scheme = $decorator->decorate($scheme);
		}

		$fieldsInfo['available'] = $availableFields;

		return $scheme;
	}

	protected function initialize()
	{
		/** @global CMain $APPLICATION */
		global $APPLICATION;

		$this->userID = CCrmSecurityHelper::GetCurrentUserID();

		$this->arResult = $this->prepareParameters($this->arParams);

		$this->guid = $this->arResult['GUID'];
		$this->configID = $this->arResult['CONFIG_ID'] ?? $this->guid;

		$this->entityID = $this->arResult['ENTITY_ID'];

		if (!empty($this->arResult['ENTITY_TYPE_ID']))
		{
			$this->entityTypeID = $this->arResult['ENTITY_TYPE_ID'];
			$this->entityTypeName = CCrmOwnerType::ResolveName($this->entityTypeID);
			$this->arResult['ENTITY_TYPE_NAME'] = $this->entityTypeName;
		}
		elseif ($this->arResult['ENTITY_TYPE_NAME'])
		{
			$this->entityTypeName = $this->arResult['ENTITY_TYPE_NAME'];
			$this->entityTypeID = CCrmOwnerType::ResolveID($this->entityTypeName);
			$this->arResult['ENTITY_TYPE_ID'] = $this->entityTypeID;
		}

		$extrasCategoryId = $this->arParams['EXTRAS']['CATEGORY_ID'] ?? null;
		$contextCategoryId = $this->arParams['CONTEXT']['PARAMS']['CATEGORY_ID'] ?? null;

		$this->categoryId = (int)($extrasCategoryId ?? $contextCategoryId);

		if (empty($this->arResult['ENTITY_TYPE_TITLE']))
		{
			$this->arResult['ENTITY_TYPE_TITLE'] = Main\Text\HtmlFilter::encode(
				CCrmOwnerType::GetDescription($this->entityTypeID)
			);
		}

		if (empty($this->arResult['ADDITIONAL_FIELDS_DATA']))
		{
			$this->arResult['ADDITIONAL_FIELDS_DATA'] = $this->getAdditionalFieldsData();
		}

		$this->arResult['MAIN_CAN_HANDLE_UF_TOOLTIPS'] = method_exists(
			Main\UserField\Dispatcher::class,
			'prepareFieldInfo',
		);

		$this->arResult['SYSTEM_FIELD_FEATURE_FLAGS'] = (new EditorSettingsFeatureFlags())->getFlags();

		$this->arResult['HOST_COLUMN_FOR_QUICK_EDITOR_ID'] = $this->arParams['HOST_COLUMN_FOR_QUICK_EDITOR_ID'] ?? null;

		$this->prepareConfig();

		$this->arResult['ENABLE_SETTINGS_FOR_ALL'] = Container::getInstance()
			->getUserPermissions()
			->entityEditor()
			->canEditCommonView(is_numeric($this->entityTypeID) ? (int)$this->entityTypeID : null, $this->categoryId)
		;

		//region CAN_UPDATE_PERSONAL_CONFIGURATION && CAN_UPDATE_COMMON_CONFIGURATION
		$this->arResult['CAN_UPDATE_PERSONAL_CONFIGURATION'] = true;
		$this->arResult['CAN_UPDATE_COMMON_CONFIGURATION'] = self::canManageCommonViews($this->entityTypeID, $this->categoryId);

		if(!isset($this->arParams['~ENABLE_CONFIGURATION_UPDATE']))
		{
			if(isset($this->arParams['~ENABLE_PERSONAL_CONFIGURATION_UPDATE']))
			{
				$this->arResult['CAN_UPDATE_PERSONAL_CONFIGURATION'] = $this->arParams['~ENABLE_PERSONAL_CONFIGURATION_UPDATE'];
			}

			if($this->arResult['CAN_UPDATE_COMMON_CONFIGURATION']
				&& isset($this->arParams['~ENABLE_COMMON_CONFIGURATION_UPDATE'])
				&& !$this->arParams['~ENABLE_COMMON_CONFIGURATION_UPDATE']
			)
			{
				$this->arResult['CAN_UPDATE_COMMON_CONFIGURATION'] = false;
			}
		}
		elseif(!$this->arParams['~ENABLE_CONFIGURATION_UPDATE'])
		{
			$this->arResult['CAN_UPDATE_PERSONAL_CONFIGURATION'] = false;
			if($this->arResult['CAN_UPDATE_COMMON_CONFIGURATION'])
			{
				$this->arResult['CAN_UPDATE_COMMON_CONFIGURATION'] = false;
			}
		}
		//endregion

		$this->arResult['ENTITY_CONFIG_SIGNED_PARAMS'] = method_exists($this, 'getSignedConfigParameters') ? $this->getSignedConfigParameters() : '';

		$this->initPull();

		$this->arResult['PATH_TO_ENTITY_DETAILS'] = CCrmOwnerType::GetDetailsUrl(
			$this->entityTypeID,
			$this->entityID,
			true,
			array()
		);
		$this->arResult['PATH_TO_CONTACT_CREATE'] = CComponentEngine::makePathFromTemplate(
			\CrmCheckPath(
				'PATH_TO_CONTACT_DETAILS',
				$this->arParams['~PATH_TO_CONTACT_DETAILS'] ?? '',
				$APPLICATION->GetCurPage().'?contact_id=#contact_id#&details'
			),
			array('contact_id' => 0)
		);
		$this->arResult['PATH_TO_CONTACT_EDIT'] = CComponentEngine::makePathFromTemplate(
			\CrmCheckPath(
				'PATH_TO_CONTACT_DETAILS',
				$this->arParams['~PATH_TO_CONTACT_DETAILS'] ?? '',
				$APPLICATION->GetCurPage().'?contact_id=#contact_id#&details'
			),
			array('contact_id' => '#id#')
		);
		$this->arResult['PATH_TO_CONTACT_REQUISITE_SELECT'] = \CrmCheckPath(
			'PATH_TO_CONTACT_REQUISITE_SELECT',
			$this->arParams['~PATH_TO_CONTACT_REQUISITE_SELECT'] ?? '',
			$APPLICATION->GetCurPage().'?contact_id=#contact_id#&requisiteselect'
		);
		$this->arResult['PATH_TO_COMPANY_CREATE'] = CComponentEngine::makePathFromTemplate(
			\CrmCheckPath(
				'PATH_TO_COMPANY_DETAILS',
				$this->arParams['~PATH_TO_COMPANY_DETAILS'] ?? '',
				$APPLICATION->GetCurPage().'?company_id=#company_id#&details'
			),
			array('company_id' => 0)
		);
		$this->arResult['PATH_TO_COMPANY_EDIT'] = CComponentEngine::makePathFromTemplate(
			\CrmCheckPath(
				'PATH_TO_COMPANY_DETAILS',
				$this->arParams['~PATH_TO_COMPANY_DETAILS'] ?? '',
				$APPLICATION->GetCurPage().'?company_id=#company_id#&details'
			),
			array('company_id' => "#id#")
		);
		$this->arResult['PATH_TO_COMPANY_REQUISITE_SELECT'] = \CrmCheckPath(
			'PATH_TO_COMPANY_REQUISITE_SELECT',
			$this->arParams['~PATH_TO_COMPANY_REQUISITE_SELECT'] ?? '',
			$APPLICATION->GetCurPage().'?company_id=#company_id#&requisiteselect'
		);

		$this->arResult['PATH_TO_REQUISITE_EDIT'] = '/bitrix/components/bitrix/crm.requisite.details/slider.ajax.php?requisite_id=#requisite_id#&'.bitrix_sessid_get();

		$this->arResult['USER_FIELD_FILE_URL_TEMPLATE'] = ($this->arParams['~USER_FIELD_FILE_URL_TEMPLATE'] ?? null);

		//region Permissions
		$userPermissions = CCrmPerms::GetCurrentUserPermissions();

		$clientCategoryParams = \CCrmComponentHelper::getEntityClientFieldCategoryParams((int)$this->entityTypeID, $this->categoryId);

		$this->arResult['CAN_CREATE_CONTACT'] = \CCrmContact::CheckCreatePermission($userPermissions, $clientCategoryParams[CCrmOwnerType::Contact]['categoryId'] ?? 0);
		$this->arResult['CAN_CREATE_COMPANY'] = \CCrmCompany::CheckCreatePermission($userPermissions, $clientCategoryParams[CCrmOwnerType::Company]['categoryId'] ?? 0);
		//endregion

		$this->arResult['LANGUAGES'] = $this->loadLanguages();

		//region Attribute configuration
		$this->arResult['ATTRIBUTE_CONFIG'] = null;
		if(self::isAdminForEntity($this->entityTypeID, $this->categoryId))
		{
			$arParamsAttributeConfig = $this->arParams['~ATTRIBUTE_CONFIG'] ?? null;
			$this->arResult['ATTRIBUTE_CONFIG'] = is_array($arParamsAttributeConfig) ?
				$this->arParams['~ATTRIBUTE_CONFIG'] : null;
			if(isset($this->arResult['ATTRIBUTE_CONFIG']))
			{
				$isPermitted = FieldAttributeManager::isEnabled();
				$isPhaseDependent = FieldAttributeManager::isPhaseDependent();
				$isEntitySupported = FieldAttributeManager::isEntitySupported((int)$this->entityTypeID);
				$this->arResult['ATTRIBUTE_CONFIG']['IS_PERMITTED'] = $isPermitted;
				$this->arResult['ATTRIBUTE_CONFIG']['IS_PHASE_DEPENDENT'] = $isPhaseDependent;
				$this->arResult['ATTRIBUTE_CONFIG']['IS_ATTR_CONFIG_BUTTON_HIDDEN'] = !$isEntitySupported;
				if(!($isPermitted && $isPhaseDependent))
				{
					$this->arResult['ATTRIBUTE_CONFIG']['LOCK_SCRIPT'] =
						RestrictionManager::getAttributeConfigRestriction()->prepareInfoHelperScript();
				}
				unset($isPermitted, $isPhaseDependent, $isEntitySupported);
			}
		}
		//endregion

		//Bizproc
		$this->arResult['BIZPROC_MANAGER_CONFIG'] = [];
		$bizprocEventType = $this->entityID === 0 ? CCrmBizProcEventType::Create : CCrmBizProcEventType::Edit;
		$documentType = CCrmBizProcHelper::ResolveDocumentType($this->entityTypeID);

		$hasBizprocAutoStartParameters = $documentType && CCrmBizProcHelper::HasParameterizedAutoWorkflows(
			$this->entityTypeID,
			$bizprocEventType,
			$this->categoryId
		);

		if (
			$documentType
			&& (
				$hasBizprocAutoStartParameters
				|| method_exists(Starter::class, 'hasAutoStartParametersAction')
			)
		)
		{
			$bizprocStarterData = [
				'hasParameters' => $hasBizprocAutoStartParameters,
				'autoExecuteType' => $bizprocEventType,
				'categoryId' => $this->categoryId,
				'fieldName' => 'bizproc_parameters',
				'signedDocumentType' => CBPDocument::signDocumentType($documentType)
			];

			if ($this->entityID > 0)
			{
				$bizprocStarterData['signedDocumentId'] = CBPDocument::signDocumentType(CCrmBizProcHelper::ResolveDocumentId($this->entityTypeID, $this->entityID));
			}

			$this->arResult['BIZPROC_MANAGER_CONFIG'] = $bizprocStarterData;
		}
		//end Bizproc

		//Rest placement and userfield types
		$this->arResult['REST_USE'] = false;
		$this->arResult['REST_PLACEMENT_TAB_CONFIG'] = [
			'detail_tab_placement' => CCrmOwnerType::IsDefined($this->entityTypeID)
				? AppPlacement::getDetailTabPlacementCode($this->entityTypeID)
				: '',
		];
		$this->arResult['USERFIELD_TYPE_ADDITIONAL'] = array();
		if(
			$this->arParams['ENABLE_USER_FIELD_CREATION'] !== false
			&& in_array(
				$this->entityTypeID,
				array(
					CCrmOwnerType::Company,
					CCrmOwnerType::Contact,
					CCrmOwnerType::Deal,
					CCrmOwnerType::Lead,
					CCrmOwnerType::Quote,
					CCrmOwnerType::Invoice,
				))
			&& Main\ModuleManager::isModuleInstalled('rest')
		)
		{
			$this->arResult['REST_USE'] = true;

			$this->arResult['USERFIELD_TYPE_ADDITIONAL'] = $this->getAdditionalUserFieldTypeList();
			$this->arResult['USERFIELD_TYPE_REST_CREATE_URL'] = \Bitrix\Rest\Marketplace\Url::getBookletUrl(
				'crm_field',
				'crm_' . $this->configID . '_add_field'
			);
			$this->arResult['REST_PLACEMENT_TAB_CONFIG']['placement'] = UserFieldType::PLACEMENT_UF_TYPE;
		}
		//end Rest placement and userfield types

		$this->arResult['ENTITY_CONFIG_OPTIONS'] = $this->getEntityConfigOptions();

		$this->arResult['EDITOR_OPTIONS'] = [
			'show_always' => 'Y',
			'useHumanResourcesModule' => HumanResources::getInstance()->isUsed() ? 'Y' : 'N',
			'useOnAddOnUpdateSegregation' => ScopeAccess::getInstance('crm')->canUseOnAddOnUpdateSegregation() ? 'Y' : 'N',
		];
		$this->arResult['AI_FILL_POLICY_SETTINGS'] = FieldFillPolicyService::getInstance()
			->getEditorSettings((int)$this->entityTypeID)
		;
		$this->arResult['ENTITY_CONFIG_CATEGORY_NAME'] = $this->getConfigurationCategoryName();

		if ($this->arResult['READ_ONLY'])
		{
			//region Spotlight
			$this->arResult['ENABLE_INLINE_EDIT_SPOTLIGHT'] = false;
			//endregion
		}
		else
		{
			//region Spotlight
			$this->arResult['INLINE_EDIT_SPOTLIGHT_ID'] = "crm-entity-editor-inline-edit-hint";
			$spotlight = new Spotlight($this->arResult['INLINE_EDIT_SPOTLIGHT_ID']);
			$spotlight->setUserType(Spotlight::USER_TYPE_OLD);
			$this->arResult['ENABLE_INLINE_EDIT_SPOTLIGHT'] = $spotlight->isAvailable();
			//endregion
		}

		if (\Bitrix\Crm\Integration\Calendar::isResourceBookingAvailableForEntity($this->arParams['USER_FIELD_ENTITY_ID']))
		{
			\Bitrix\Main\Loader::includeModule('calendar');
		}

		$this->arResult['CONTEXT']['EDITOR_CONFIG_ID'] = $this->configID;

		$this->arResult['MESSAGES'] = (array)($this->arParams['MESSAGES'] ?? []);

		if ($this->arResult['ENABLE_PAGE_TITLE_CONTROLS'] && $this->arResult['ENABLE_PAGE_TITLE_CONTROLS_VIA_TOOLBAR'])
		{
			UI\Toolbar\Facade\Toolbar::enableMultiLineTitle();

			if ($this->arResult['ENABLE_PAGE_TITLE_COPY_URL'])
			{
				UI\Toolbar\Facade\Toolbar::setCopyLinkButton([
					'title' => $this->arResult['MESSAGES']['COPY_PAGE_URL'] ?? null,
					'successfulCopyMessage' => $this->arResult['MESSAGES']['PAGE_URL_COPIED'] ?? null,
				]);
			}
			if ($this->arResult['ENABLE_PAGE_TITLE_EDIT'])
			{
				UI\Toolbar\Facade\Toolbar::addEditableTitle();
			}
		}

		$this->prepareRestrictions();
		$this->prepareEntityData();
	}

	protected function prepareEntityData(): void
	{
		(new LastCommunicationTimeFormatter())->formatDetailDate($this->arResult['ENTITY_DATA']);
		$data = \Bitrix\Crm\Component\Utils\JsonCompatibleConverter::convert($this->arResult['ENTITY_DATA'] ?? []);
		if (isset($data['sort']) && is_array($data['sort']))
		{
			$data['sort'] = array_map('intval', $data['sort']);
		}

		$this->arResult['PREPARED_ENTITY_DATA'] = $data;
	}

	protected function initPull(): void
	{
		if ($this->entityID > 0)
		{
			$pullManager = Container::getInstance()->getPullManager();
			$this->arResult['PULL_TAG'] = $pullManager->subscribeOnItemUpdate(
				$this->entityTypeID,
				$this->entityID
			);
			$this->arResult['PULL_MODULE_ID'] = 'crm';
			$this->arResult['CAN_USE_PULL'] = Main\Config\Option::get('crm', 'can_use_pull_in_entity_editor', 'Y');

			$this->initCardViewPull($pullManager);
		}
	}

	// only the page subscribes: a result taken without the template (layout loader, mobile form) does it on its own
	private function initCardViewPull(PullManager $pullManager): void
	{
		if (!empty($this->arParams['SKIP_TEMPLATE']))
		{
			return;
		}

		$entityTypeId = (int)$this->entityTypeID;
		if ($entityTypeId !== CCrmOwnerType::Deal && !CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId))
		{
			return;
		}

		$view = ViewKey::fromConfigId((string)$this->configID);
		if ($view === null)
		{
			return;
		}

		$pullTag = $pullManager->subscribeOnCardView($view->getConfigId());
		if ($pullTag === null)
		{
			return;
		}

		$view = $view->withScope(
			(string)($this->arResult['ENTITY_CONFIG_SCOPE'] ?? ''),
			(int)($this->arResult['USER_SCOPE_ID'] ?? 0),
		);
		$this->arResult['CARD_VIEW'] = [
			'view' => $view->toArray(),
			'pullTag' => $pullTag,
		];
	}

	protected function getDefaultFieldOptionFlags(int $entityTypeId, string $fieldName): int
	{
		if (CCrmOwnerType::IsDefined($entityTypeId))
		{
			if ($fieldName === 'CLIENT')
			{
				return 1; // showAlways
			}
		}

		return 0;
	}

	protected function prepareDefaultOptionFlags()
	{
		$entityTypeId =
			isset($this->arResult['ENTITY_TYPE_ID'])
				? (int)$this->arResult['ENTITY_TYPE_ID']
				: CCrmOwnerType::Undefined
		;

		if (!CCrmOwnerType::IsDefined($entityTypeId))
		{
			return;
		}

		$configs = [];
		if (is_array($this->arParams['~ENTITY_CONFIG']))
		{
			$configs[] = &$this->arParams['~ENTITY_CONFIG'];
		}
		if (is_array($this->arResult['ENTITY_CONFIG']))
		{
			$configs[] = &$this->arResult['ENTITY_CONFIG'];
		}

		foreach ($configs as &$config)
		{
			foreach ($config as &$section)
			{
				if (
					isset($section['type'])
					&& $section['type'] === 'section'
					&& is_array($section['elements'])
				)
				{
					foreach ($section['elements'] as &$element)
					{
						if (isset($element['name']))
						{
							$optionFlags = $this->getDefaultFieldOptionFlags($entityTypeId, $element['name']);
							if ($optionFlags > 0)
							{
								$element['optionFlags'] = $optionFlags;
							}
						}
					}
				}
			}
		}
	}

	protected function prepareConfig()
	{
		$this->prepareDefaultOptionFlags();
		$this->sealLayoutOfTheCardAnew();
		parent::prepareConfig();
	}

	/**
	 * What the card carries in the layout it hands over is sealed for the card alone. It is sealed anew for the
	 * layout this editor draws, so that out of a saved layout only a block of that very layout is ever opened.
	 */
	private function sealLayoutOfTheCardAnew(): void
	{
		$ofTheParams = $this->arParams['~ENTITY_CONFIG'] ?? null;
		$ofTheResult = $this->arResult['ENTITY_CONFIG'] ?? null;

		$anew = null;
		if (is_array($ofTheParams))
		{
			$anew = $this->withoutClosedElements($ofTheParams, EditorLayoutConcealment::LAYOUT_OF_CARD);
			$this->arParams['~ENTITY_CONFIG'] = $anew;
		}
		if (is_array($ofTheResult))
		{
			$this->arResult['ENTITY_CONFIG'] = $anew !== null && $ofTheResult === $ofTheParams
				? $anew
				: $this->withoutClosedElements($ofTheResult, EditorLayoutConcealment::LAYOUT_OF_CARD)
			;
		}
	}

	/**
	 * The layout without the elements of the system fields closed to the reader. They are carried in the data
	 * of their sections, so that the reader saving the layout keeps them.
	 *
	 * @param string $carriedFor the layout the elements carried in the given one were sealed for
	 */
	private function withoutClosedElements(array $config, string $carriedFor): array
	{
		$concealment = $this->layoutConcealment ??= new EditorLayoutConcealment();
		$entityTypeId = (int)$this->entityTypeID;

		return $concealment->forEditor(
			$concealment->restore($config, $entityTypeId, $carriedFor),
			$entityTypeId,
			(string)$this->configID,
			Container::getInstance()->getContext()->getUserId(),
			array_map('strval', array_column($this->arResult['ENTITY_FIELDS'] ?? [], 'name')),
		);
	}

	protected function getDefaultEntityConfigOptions(): array
	{
		return [
			'client_layout' => \Bitrix\Crm\Settings\LayoutSettings::getCurrent()->getClientLayoutType()
		];
	}

	protected function getAdditionalUserFieldTypeList(): array
	{
		$typeList = array();
		if(Main\Loader::includeModule('rest'))
		{
			$handlerList = \Bitrix\Rest\PlacementTable::getHandlersList(\Bitrix\Rest\Api\UserFieldType::PLACEMENT_UF_TYPE);
			foreach($handlerList as $handlerInfo)
			{
				$typeList[] = array(
					'USER_TYPE_ID' => \Bitrix\Rest\UserField\Callback::getUserTypeId($handlerInfo),
					'TITLE' => $handlerInfo['TITLE'],
					'LEGEND' => $handlerInfo['COMMENT']
				);
			}
		}

		return $typeList;
	}

	protected function prepareRestrictions(): void
	{
		$ufAccessRightsRestriction = RestrictionManager::getUfAccessRightsRestriction();
		$ufAddRestriction = RestrictionManager::getUserFieldAddRestriction();
		$ufResourceBookingRestriction = RestrictionManager::getResourceBookingRestriction();

		$isUfAccessRightsPermitted = $ufAccessRightsRestriction->hasPermission();
		$isUfAddPermitted = !$ufAddRestriction->isExceeded($this->entityTypeID);
		$isResourceBookingPermitted = $ufResourceBookingRestriction->hasPermission();

		$fieldsInfo = $this->getFieldsInfo($this->arResult['ENTITY_FIELDS'], $this->arResult['ENTITY_DATA']);
		$unavailableRequiredFields = $this->getUnavailableRequiredFields($fieldsInfo['available'], $fieldsInfo['required']);

		$this->arResult['RESTRICTIONS'] = [
			'userFieldAccessRights' => [
				'isPermitted' => $isUfAccessRightsPermitted,
				'restrictionCallback' => $isUfAccessRightsPermitted ? '' : $ufAccessRightsRestriction->prepareInfoHelperScript(),
			],
			'userFieldAdd' => [
				'isPermitted' => $isUfAddPermitted,
				'restrictionCallback' => $isUfAddPermitted ? '' : $ufAddRestriction->prepareInfoHelperScript(),
			],
			'userFieldResourceBooking' => [
				'isPermitted' => $isResourceBookingPermitted,
				'restrictionCallback' => $isResourceBookingPermitted ? '' : $ufResourceBookingRestriction->prepareInfoHelperScript(),
			],
			'unavailableRequiredFields' => $unavailableRequiredFields,
		];
	}

	private function getAdditionalFieldsData(): array
	{
		$entityId = $this->entityID;
		if ($entityId <= 0)
		{
			return [];
		}

		$repository = Repository::createFromId($this->entityTypeID, $entityId);
		if (!$repository)
		{
			return [];
		}

		$contextManager = new ContextManager();

		return [
			'context' => [
				'data' => $contextManager->getData(),
				'fields' => $repository->getFieldsData(),
			],
		];
	}

	private static function setOpportunityWithCurrencyDefaultOptions(array $schemeElement): array {
		$schemeElement['options']['isPayButtonVisible'] = $schemeElement['options']['isPayButtonVisible'] ?? 'true';
		$schemeElement['options']['isPaymentDocumentsVisible'] = $schemeElement['options']['isPaymentDocumentsVisible'] ?? 'true';

		return $schemeElement;
	}

	protected function getSavedScopeAndConfiguration(EntityEditorConfiguration $configuration, $configScope, bool $isForceDefaultConfig): array
	{
		$scopeConfigId = (empty($this->arResult['SCOPE_PREFIX'])
			? $this->configID
			: $this->arResult['SCOPE_PREFIX']
		);
		if (!$configScope)
		{
			$configScope = EntityEditorConfigScope::UNDEFINED;
		}
		if (!EntityEditorConfigScope::isDefined($configScope))
		{
			$baseScope =
				($this->arParams['ENTITY_ID'] > 0)
					? Scope::getScopeNameOnUpdate('crm', $scopeConfigId)
					: Scope::getScopeNameOnAdd('crm', $scopeConfigId)
			;

			$configScope = $configuration->getScope($baseScope, true);

			if (!$configScope)
			{
				$configScope = $configuration->getScope($scopeConfigId);
			}
		}

		$userScopeId = null;
		if (is_array($configScope))
		{
			$userScopeId = $configScope['userScopeId'];
			$configScope = $configScope['scope'];
		}

		$configScope = $this->rewriteConfigScopeByUserPermission($configScope);

		$userScopes = null;
		if (isset($scopeConfigId))
		{
			$moduleId = ($this->arParams['MODULE_ID'] ?? null);
			$userScopes = Scope::getInstance()->getUserScopesEntityEditor($scopeConfigId, $moduleId);
		}

		$config = null;
		if (!$isForceDefaultConfig)
		{
			[$config, $configScope] = $this->getConfigByScope($configuration, $configScope, $userScopeId, $userScopes);
		}

		if (
			(!$config && $configScope === EntityEditorConfigScope::CUSTOM)
			|| $configScope === EntityEditorConfigScope::UNDEFINED
		)
		{
			$configScope = is_array($configuration->get($this->configID, EntityEditorConfigScope::PERSONAL))
				? EntityEditorConfigScope::PERSONAL
				: EntityEditorConfigScope::COMMON;
		}

		return [$configScope, $config, $userScopes, $userScopeId];
	}

	private function rewriteConfigScopeByUserPermission(?string $configScope): ?string
	{
		$isPersonalViewAllowed = Container::getInstance()->getUserPermissions()->entityEditor()->canSwitchToPersonalView($this->entityTypeID, $this->categoryId);

		if ($configScope === EntityEditorConfigScope::PERSONAL && !$isPersonalViewAllowed)
		{
			$configScope = EntityEditorConfigScope::COMMON;
		}

		$this->arResult['PERSONAL_VIEW_ALLOWED'] = $isPersonalViewAllowed;

		return $configScope;
	}

	/**
	 * @param EntityEditorConfiguration $configuration
	 * @param string|null $configScope
	 * @param mixed $userScopeId
	 * @param array|null $userScopes
	 * @return array
	 */
	private function getConfigByScope(EntityEditorConfiguration $configuration, ?string $configScope, mixed $userScopeId, ?array $userScopes): array
	{
		$config = null;

		if ($configScope === UI\Form\EntityEditorConfigScope::CUSTOM)
		{
			if (array_key_exists($userScopeId, $userScopes))
			{
				$config = Scope::getInstance()->getScopeById($userScopeId);
			}
			if (!$config)
			{
				$configScope = UI\Form\EntityEditorConfigScope::UNDEFINED;
			}
		}

		if (!$config && UI\Form\EntityEditorConfigScope::isDefined($configScope))
		{
			$config = $configuration->get($this->configID, $configScope);
		} elseif (!$config)
		{
			//Try to resolve current scope by stored configuration
			$config = $configuration->get($this->configID, UI\Form\EntityEditorConfigScope::PERSONAL);
			if (is_array($config) && !empty($config))
			{
				$configScope = UI\Form\EntityEditorConfigScope::PERSONAL;
			} else
			{
				$config = $configuration->get($this->configID, UI\Form\EntityEditorConfigScope::COMMON);
				$configScope = UI\Form\EntityEditorConfigScope::COMMON;
			}
		}

		return array($config, $configScope);
	}

	protected function getUnavailableRequiredFields(
		array $availableFields,
		array $requiredFields,
	): array
	{
		$unavailableFieldsChecker = new UnavailableFieldsChecker(
			$availableFields,
			$requiredFields,
			$this->entityTypeID,
			$this->categoryId,
		);

		return $unavailableFieldsChecker->getUnavailableRequiredFields();
	}
}
