<?php

if(!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED!==true)die();

use Bitrix\Crm\Agent\Quote\StorageElementIdsToAttachedObject;
use Bitrix\Crm\Component\EntityDetails\FactoryBased;
use Bitrix\Crm\Contact;
use Bitrix\Crm\Conversion\ConversionManager;
use Bitrix\Crm\Conversion\DealConversionWizard;
use Bitrix\Crm\Conversion\EntityConversionConfig;
use Bitrix\Crm\EO_Company;
use Bitrix\Crm\Integration\Disk\AttachedObjectService;
use Bitrix\Crm\Integration\StorageManager;
use Bitrix\Crm\Integration\StorageType;
use Bitrix\Crm\Integration\UI\EntityEditor\DefaultEntityConfig\QuoteDefaultEntityConfig;
use Bitrix\Crm\Item;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Kanban\Entity\Deadlines\DeadlinesStageManager;
use Bitrix\Crm\Kanban\ViewMode;
use Bitrix\Crm\MessageSender\Channel\Correspondents\ToRepository;
use Bitrix\Crm\RelationIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\EditorAdapter;
use Bitrix\Crm\Synchronization\UserFieldSynchronizer;
use Bitrix\Crm\Tracking;
use Bitrix\Crm\V2\Internal\Service\PaySystem\PrintOperation;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyRowConcealment;
use Bitrix\Main\Engine\Response;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Objectify\EntityObject;
use Bitrix\Main\Web\Uri;
use Bitrix\UI\Buttons;
use Bitrix\UI\Toolbar\ButtonLocation;

Loader::includeModule('crm');

/**
 * Class CrmQuoteDetailsComponent
 * @property Item\Quote $item
 */
class CrmQuoteDetailsComponent extends FactoryBased
{
	public const TAB_NAME_DEALS = 'tab_deals';
	public const TAB_NAME_INVOICES = 'tab_invoices';

	protected const OPEN_IN_NEW_WINDOW = true;
	protected const OPEN_IN_SAME_WINDOW = false;
	protected const WITH_SIGNATURE_AND_STAMP = false;
	protected const WITHOUT_SIGNATURE_AND_STAMP = true;

	protected const FILES_DATA = 'DISK_FILES';

	public function onPrepareComponentParams($arParams): array
	{
		$arParams['ENTITY_TYPE_ID'] = CCrmOwnerType::Quote;
		return parent::onPrepareComponentParams($arParams);
	}

	public function executeComponent()
	{
		$this->init();

		if ($this->getErrors())
		{
			if ($this->tryShowCustomErrors())
			{
				return;
			}
			$this->includeComponentTemplate();

			return;
		}

		if ($this->isPreviewItemBeforeCopyMode())
		{
			$this->item->unset(Item\Quote::FIELD_NAME_NUMBER);
		}

		if (!$this->isReadOnly() && !\CCrmOwnerType::IsSliderEnabled($this->getEntityTypeID()))
		{
			$url = Container::getInstance()->getRouter()->getItemDetailUrl($this->getEntityTypeID(), $this->getEntityID());

			$request = \Bitrix\Main\Application::getInstance()->getContext()->getRequest();
			$url->addParams($request->getQueryList()->toArray());

			LocalRedirect($url, false, '301 Moved Permanently');
		}

		$this->executeBaseLogic();

		$this->setBizprocStarterConfig();

		$this->includeComponentTemplate();
	}

	public function getEntityTypeID(): int
	{
		return \CCrmOwnerType::Quote;
	}

	protected function getSelect(): array
	{
		return array_merge(parent::getSelect(), [
			Item\Quote::FIELD_NAME_LEAD.'.EMAIL',
			Item\Quote::FIELD_NAME_LEAD.'.TITLE',
			Item\Quote::FIELD_NAME_DEAL.'.TITLE',
		]);
	}

	protected function getTitle(): string
	{
		if ($this->isPreviewItemBeforeCopyMode())
		{
			return Loc::getMessage('CRM_QUOTE_DETAILS_TITLE_COPY_MSGVER_1');
		}

		if($this->item->isNew())
		{
			return Loc::getMessage('CRM_QUOTE_DETAILS_TITLE_NEW_MSGVER_1');
		}

		return (string)$this->item->getHeading();
	}

	protected function getDeleteMessage(): string
	{
		return Loc::getMessage('CRM_QUOTE_DETAILS_DELETE_MSGVER_1');
	}

	protected function getEntityEditorMessages(): array
	{
		return [
			'COPY_PAGE_URL' => Loc::getMessage('CRM_QUOTE_DETAILS_COPY_PAGE_URL_MSGVER_1'),
			'PAGE_URL_COPIED' => Loc::getMessage('CRM_QUOTE_DETAILS_PAGE_URL_COPIED_MSGVER_1'),
			'MANUAL_OPPORTUNITY_CHANGE_MODE_TITLE' => Loc::getMessage('CRM_QUOTE_DETAILS_MANUAL_OPPORTUNITY_CHANGE_MODE_TITLE_MSGVER_1'),
			'MANUAL_OPPORTUNITY_CHANGE_MODE_TEXT' => Loc::getMessage('CRM_QUOTE_DETAILS_MANUAL_OPPORTUNITY_CHANGE_MODE_TEXT_MSGVER_1'),
		];
	}

	protected function getActivityEditorConfig(): array
	{
		return array_merge(parent::getActivityEditorConfig(),
		[
			'ENABLE_EMAIL_ADD' => true,
		]);
	}

	protected function getJsParams(): array
	{
		return array_merge(parent::getJsParams(),
		[
			'activityEditorId' => $this->getActivityEditorId(),
			'emailSettings' => $this->getEmailSettings($this->item->getPrimaryContact(), $this->item->getCompany()),
			'printTemplates' => $this->getPrintTemplates(),
			'conversion' => $this->getJsConversionParams(),
		]);
	}

	public function getEmailSettings(?Contact $contact, ?EO_Company $company): array
	{
		$isClientEmpty = is_null($contact) && is_null($company);
		$hasLead = ($this->item->getLead() !== null && !$this->item->isNew());

		$communications = [];
		if (!$isClientEmpty)
		{
			$communications = array_merge($this->getCommunications($company), $this->getCommunications($contact));
			if (!empty($communications))
			{
				$communications['type'] = 'EMAIL';
			}
		}
		elseif ($hasLead && !empty($this->item->getLead()->getEmail()) && !$this->isLeadClosed())
		{
			$communications = [
				'entityId' => $this->item->getLeadId(),
				'entityType' => \CCrmOwnerType::LeadName,
				'title' => $this->item->getLead()->getTitle(),
				'type' => 'EMAIL',
				'value' => $this->item->getLead()->getEmail(),
			];
		}

		if (!empty($communications['entityId']) && $this->isClosedEmailRecipient($communications))
		{
			$communications = [];
		}

		return [
			'communications' => [
				$communications
			],
			'subject' => $this->item->getTitle() ?? $this->item->getId(),
			'ownerType' => $this->factory->getEntityName(),
			'ownerId' => $this->item->getId(),
		];
	}

	/**
	 * Whether the client the letter of the quote is offered to is closed to the reader - the client field of the
	 * quote that holds it, or the e-mail of the client: the settings of the letter carry its name and its address.
	 */
	private function isClosedEmailRecipient(array $communication): bool
	{
		if ($this->item->isNew())
		{
			return false;
		}

		return ToRepository::isClosedRecipient(
			ItemIdentifier::createByItem($this->item),
			\CCrmOwnerType::ResolveID((string)($communication['entityType'] ?? '')),
			(int)$communication['entityId'],
			null,
			\CCrmFieldMulti::EMAIL,
		);
	}

	/**
	 * Whether the lead of the quote is closed to the reader: a lead is no client the rule of a recipient knows,
	 * its field is asked by itself.
	 */
	private function isLeadClosed(): bool
	{
		if ($this->item->isNew())
		{
			return false;
		}

		$readerId = (int)Container::getInstance()->getContext()->getUserId();
		$closedKeys = (new LegacyRowConcealment())->closedRowKeys(\CCrmOwnerType::Quote, null, $readerId);

		return isset($closedKeys[Item::FIELD_NAME_LEAD_ID]);
	}

	protected function getCommunications(?EntityObject $client): array
	{
		if (is_null($client))
		{
			return [];
		}

		$communications = [];
		if ($client instanceof Contact)
		{
			$communications = $this->getContactCommunications($client);
		}
		elseif ($client instanceof EO_Company)
		{
			$communications = $this->getCompanyCommunications($client);
		}

		return array_filter($communications, static function($value)
		{
			return !is_null($value);
		});
	}

	protected function getContactCommunications(Contact $contact): array
	{
		return [
			'entityType' => \CCrmOwnerType::ContactName,
			'entityId' => $contact->getId(),
			'entityTitle' => $contact->getFullName(),
			'value' => $contact->getEmail(),
		];
	}

	protected function getCompanyCommunications(EO_Company $company): array
	{
		return [
			'entityType' => \CCrmOwnerType::CompanyName,
			'entityId' => $company->getId(),
			'entityTitle' => $company->getTitle(),
			'value' => $company->getEmail(),
		];
	}

	protected function getPrintTemplates(): array
	{
		$paySystems = \CCrmPaySystem::GetPaySystems($this->item->getPersonTypeId());

		if (!is_array($paySystems))
		{
			return [];
		}

		$printTemplates = [];
		foreach($paySystems as $paySystem)
		{
			$file = $paySystem['~PSA_ACTION_FILE'] ?? '';
			if(preg_match('/quote(_\w+)*$/iu', $file))
			{
				$printTemplates[] = [
					'id' => (int)$paySystem['~ID'],
					'name' => $paySystem['~NAME'] ?? $paySystem['~ID']
				];
			}
		}

		return $printTemplates;
	}

	protected function initializeConversionWizardFromRequest(
		\Bitrix\Main\Request $request
	): ?\Bitrix\Crm\Conversion\EntityConversionWizard
	{
		$dealId = (int)$request->get(DealConversionWizard::QUERY_PARAM_SRC_ID);
		if ($dealId <= 0)
		{
			return null;
		}

		return DealConversionWizard::load($dealId);
	}

	protected function getJsConversionParams(): array
	{
		if ($this->item->isNew())
		{
			return [];
		}

		if (!ConversionManager::isConversionPossible($this->item))
		{
			return [];
		}

		$convertButton = $this->getConversionToolbarButton();

		$conversionConfig = ConversionManager::getConfig($this->factory->getEntityTypeId());
		if (!$conversionConfig)
		{
			return [];
		}

		$conversionParams = [
			'schemeSelector' => [
				'entityId' => $this->item->getId(),
				'containerId' => $convertButton->getMainButton()->getAttribute('id'),
				'labelId' => $convertButton->getMainButton()->getAttribute('id'),
				'buttonId' => $convertButton->getMenuButton()->getAttribute('id'),
				'analytics' => [
					'c_element' => \Bitrix\Crm\Integration\Analytics\Dictionary::ELEMENT_CONVERT_BUTTON,
				],
			],
			'converter' => [
				'configItems' => $conversionConfig->toJson(),
				'scheme' => $conversionConfig->getScheme()->toJson(true),
				'params' => [
					'serviceUrl' => \Bitrix\Main\Engine\UrlManager::getInstance()->createByBitrixComponent($this, 'convert', [
						'entityTypeId' => $this->factory->getEntityTypeId(),
						'entityId' => $this->item->getId(),
						'sessid' => bitrix_sessid(),
					]),
					'messages' => [
						'accessDenied' => Loc::getMessage('CRM_QUOTE_DETAILS_CONVERSION_ACCESS_DENIED'),
						'generalError' => Loc::getMessage('CRM_COMMON_ERROR_GENERAL'),
						'dialogTitle' => Loc::getMessage('CRM_QUOTE_DETAILS_CONVERSION_DIALOG_TITLE_MSGVER_1'),
						'syncEditorLegend' => Loc::getMessage('CRM_QUOTE_DETAILS_CONVERSION_SYNC_LEGEND_MSGVER_1'),
						'syncEditorFieldListTitle' => Loc::getMessage('CRM_QUOTE_DETAILS_CONVERSION_SYNC_FIELD_LIST'),
						'syncEditorEntityListTitle' => Loc::getMessage('CRM_QUOTE_DETAILS_CONVERSION_SYNC_ENTITY_LIST'),
						'continueButton' => Loc::getMessage('CRM_COMMON_CONTINUE'),
						'cancelButton' => Loc::getMessage('CRM_COMMON_CANCEL'),
					],
					'analytics' => [
						'c_section' => \Bitrix\Crm\Integration\Analytics\Dictionary::SECTION_QUOTE,
						'c_sub_section' => \Bitrix\Crm\Integration\Analytics\Dictionary::SUB_SECTION_DETAILS,
					],
				],
			],
		];

		$restrictions = \Bitrix\Crm\Restriction\RestrictionManager::getConversionRestriction();
		// Restrictions are relevant only to quote conversion
		if (!$restrictions->hasPermission())
		{
			$conversionParams['lockScript'] = $restrictions->prepareInfoHelperScript();
		}

		return $conversionParams;


		// return [
		// 	'scheme' => [
		// 		'messages' => $conversionConfig->getScheme()->getJavaScriptDescriptions(),
		// 	],
		// 	'schemeSelector' => [
		// 		'entityId' => $this->item->getId(),
		// 		'entityTypeId' => $this->getEntityTypeID(),
		// 		'scheme' => $conversionSchemeName,
		// 		'containerId' => $convertButton->getMainButton()->getAttribute('id'),
		// 		'labelId' => $convertButton->getMainButton()->getAttribute('id'),
		// 		'buttonId' => $convertButton->getMenuButton()->getAttribute('id'),
		// 		'originUrl' => $this->getApplication()->getCurPage(),
		// 	],
		// 	'converter' => [
		// 		'messages' => [
		// 			'accessDenied' => Loc::getMessage('CRM_QUOTE_DETAILS_CONVERSION_ACCESS_DENIED'),
		// 			'generalError' => Loc::getMessage('CRM_COMMON_ERROR_GENERAL'),
		// 			'dialogTitle' => Loc::getMessage('CRM_QUOTE_DETAILS_CONVERSION_DIALOG_TITLE_MSGVER_1'),
		// 			'syncEditorLegend' => Loc::getMessage('CRM_QUOTE_DETAILS_CONVERSION_SYNC_LEGEND_MSGVER_1'),
		// 			'syncEditorFieldListTitle' => Loc::getMessage('CRM_QUOTE_DETAILS_CONVERSION_SYNC_FIELD_LIST'),
		// 			'syncEditorEntityListTitle' => Loc::getMessage('CRM_QUOTE_DETAILS_CONVERSION_SYNC_ENTITY_LIST'),
		// 			'continueButton' => Loc::getMessage('CRM_COMMON_CONTINUE'),
		// 			'cancelButton' => Loc::getMessage('CRM_COMMON_CANCEL'),
		// 		],
		// 		'permissions' => ConversionManager::getConversionPermissions($this->item),
		// 		'settings' => [
		// 			'serviceUrl' => \Bitrix\Main\Engine\UrlManager::getInstance()->createByBitrixComponent($this, 'convert', [
		// 				'entityTypeId' => $this->factory->getEntityTypeId(),
		// 				'entityId' => $this->item->getId(),
		// 				'sessid' => bitrix_sessid(),
		// 			]),
		// 			'config' => $conversionConfig->toJavaScript(),
		// 			'scheme' => $conversionConfig->getScheme()->toJson(),
		// 		],
		// 	],
		// ];
	}

	protected function getJsMessages(): array
	{
		return array_merge(parent::getJsMessages(), [
			'deleteItemTitle' => Loc::getMessage('CRM_QUOTE_DETAILS_DELETE_CONFIRMATION_TITLE_MSGVER_1'),
			'deleteItemMessage' => Loc::getMessage('CRM_QUOTE_DETAILS_DELETE_CONFIRMATION_MESSAGE_MSGVER_1'),
			'template' => Loc::getMessage('CRM_QUOTE_DETAILS_JS_TEMPLATE'),
			'selectTemplate' => Loc::getMessage('CRM_QUOTE_DETAILS_JS_SELECT_TEMPLATE'),
			'print' => Loc::getMessage('CRM_QUOTE_DETAILS_JS_PRINT'),
			'errorNoPrintTemplates' => Loc::getMessage('CRM_QUOTE_DETAILS_JS_ERROR_NO_TEMPLATES'),
			'errorNoEmailSettings' => Loc::getMessage('CRM_QUOTE_DETAILS_JS_ERROR_NO_EMAIL_SETTINGS'),
		]);
	}

	protected function getToolbarParameters(): array
	{
		$parameters = parent::getToolbarParameters();
		$buttons = $parameters['buttons'] ?? [];

		if(!$this->item->isNew())
		{
			if (\CCrmQuote::allowLegacyPrintDocuments())
			{
				$buttons[ButtonLocation::RIGHT][] = $this->getActionsToolbarButton();
			}

			if (ConversionManager::isConversionPossible($this->item))
			{
				$buttons[ButtonLocation::RIGHT][] = $this->getConversionToolbarButton();
			}
		}

		$parameters['buttons'] = $buttons;

		return $parameters;
	}

	protected function getActionsToolbarButton(): Buttons\Button
	{
		return new Buttons\Button([
			'text' => Loc::getMessage('CRM_QUOTE_DETAILS_BUTTON_ACTIONS'),
			'color' => Buttons\Color::LIGHT_BORDER,
			'menu' => [
				'items' => [
					[
						'text' => Loc::getMessage('CRM_QUOTE_DETAILS_BUTTON_ACTIONS_PRINT'),
						'onclick' => $this->compileJsForPrintButton(static::WITH_SIGNATURE_AND_STAMP),
					],
					[
						'text' => Loc::getMessage('CRM_QUOTE_DETAILS_BUTTON_ACTIONS_PRINT_BLANK_MSGVER_1'),
						'onclick' => $this->compileJsForPrintButton(static::WITHOUT_SIGNATURE_AND_STAMP),
					],
					[
						'text' => Loc::getMessage('CRM_QUOTE_DETAILS_BUTTON_ACTIONS_PDF'),
						'onclick' => $this->compileJsForPdfButton(static::WITH_SIGNATURE_AND_STAMP),
					],
					[
						'text' => Loc::getMessage('CRM_QUOTE_DETAILS_BUTTON_ACTIONS_PDF_BLANK'),
						'onclick' => $this->compileJsForPdfButton(static::WITHOUT_SIGNATURE_AND_STAMP),
					],
					[
						'text' => Loc::getMessage('CRM_QUOTE_DETAILS_BUTTON_ACTIONS_EMAIL'),
						'onclick' => new Buttons\JsEvent('BX.Crm.ItemDetailsComponent:onClickEmail'),
					],
				]
			],
		]);
	}

	protected function compileJsForPrintButton(bool $isBlank): Buttons\JsCode
	{
		$linkPrint = Container::getInstance()->getRouter()->getQuotePrintUrl($this->item->getId(), $isBlank);

		$eventData = $this->getJsEventData($linkPrint, static::OPEN_IN_NEW_WINDOW);
		return new Buttons\JsCode(
			"BX.Event.EventEmitter.emit('BX.Crm.ItemDetailsComponent:onClickPrint', $eventData)"
		);
	}

	protected function compileJsForPdfButton(bool $isBlank): Buttons\JsCode
	{
		$linkPdf = Container::getInstance()->getRouter()->getQuotePdfUrl($this->item->getId(), $isBlank);

		$eventData = $this->getJsEventData($linkPdf, static::OPEN_IN_SAME_WINDOW);
		return new Buttons\JsCode(
			"BX.Event.EventEmitter.emit('BX.Crm.ItemDetailsComponent:onClickPdf', $eventData)"
		);
	}

	protected function getJsEventData(Uri $link, bool $openInNewWindow): string
	{
		$eventData = [
			'link' => $link,
			'openInNewWindow' => $openInNewWindow
		];

		return \CUtil::PhpToJSObject($eventData);
	}

	protected function getConversionToolbarButton(): Buttons\Split\Button
	{
		$convertButton = new Bitrix\UI\Buttons\Split\Button([
			'color' => Buttons\Color::LIGHT_BORDER,
		]);

		$convertButton->getMainButton()->addAttribute('id', 'crm-quote-details-convert-main-button');
		$convertButton->getMenuButton()->addAttribute('id', 'crm-quote-details-convert-button');
		$convertButton->setStyle(Buttons\AirButtonStyle::FILLED);

		return $convertButton;
	}

	public function getInlineEditorEntityConfig(): array
	{
		$sections = [];
		$sections[] = [
			'name' => 'main',
			'title' => QuoteDefaultEntityConfig::getMainSectionTitle(),
			'type' => 'section',
			'elements' => [
				['name' => Item\Quote::FIELD_NAME_TITLE],
				['name' => EditorAdapter::FIELD_OPPORTUNITY],
				['name' => EditorAdapter::FIELD_CLIENT],
			],
		];
		return $sections;
	}

	public function getEditorEntityConfig(): array
	{
		$userFieldNames = array_keys($this->prepareEntityUserFields());

		return (new QuoteDefaultEntityConfig($userFieldNames))->get();
	}

	protected function getDefaultTabInfoByCode(string $tabCode): ?array
	{
		if ($tabCode === static::TAB_NAME_DEALS)
		{
			// The deal the quote is made of is named only to a reader the deal of the quote is not closed to; the
			// others get the list, the way the legacy card of a deal treats its quote.
			if (
				$this->item->getDealId() > 0
				&& !$this->editorAdapter->isSystemFieldUnavailable(Item\Quote::FIELD_NAME_DEAL_ID)
				&& $this->item->getDeal()
				&& !$this->item->isNew()
			)
			{
				$dealTitle = htmlspecialcharsbx($this->item->getDeal()->getTitle());
				$linkToDealDetails = Container::getInstance()->getRouter()->getItemDetailUrl(\CCrmOwnerType::Deal, $this->item->getDealId());

				return [
					'id' => static::TAB_NAME_DEALS,
					'name' => Loc::getMessage('CRM_COMMON_DEALS'),
					'html' => Loc::getMessage(
						'CRM_QUOTE_DETAILS_CONVERTED_FROM_DEAL_MSGVER_1',
						['#TITLE#' => $dealTitle, '#URL#' => $linkToDealDetails]
					),
					'enabled' => !$this->item->isNew(),
				];
			}

			return [
				'id' => static::TAB_NAME_DEALS,
				'name' => Loc::getMessage('CRM_COMMON_DEALS'),
				'loader' => [
					'serviceUrl' => '/bitrix/components/bitrix/crm.deal.list/lazyload.ajax.php?&site='.SITE_ID.'&'.bitrix_sessid_get(),
					'componentData' => [
						'template' => '',
						'signedParameters' => \CCrmInstantEditorHelper::signComponentParams([
							'DEAL_COUNT' => static::MAX_ENTITIES_IN_TAB,
							'INTERNAL_FILTER' => [$this->getEntityName().'_ID' => $this->item->getId()],
							'GRID_ID_SUFFIX' => $this->getGuid(),
							'TAB_ID' => static::TAB_NAME_DEALS,
							'ENABLE_TOOLBAR' => true,
							'PRESERVE_HISTORY' => true,
							'EXTENDED_INTERNAL_MODE' => true,
							'ENABLE_GROUP_ACTIONS' => 'Y',
							// compatible entity-specific event name
							'ADD_EVENT_NAME' => 'CrmCreateDealFrom'.mb_convert_case($this->getEntityName(), MB_CASE_TITLE),
							'ANALYTICS' => [
								// we dont know where from this component was opened from - it could be anywhere on portal
								'c_section' => \Bitrix\Crm\Integration\Analytics\Dictionary::SECTION_QUOTE,
								'c_sub_section' => \Bitrix\Crm\Integration\Analytics\Dictionary::SUB_SECTION_DETAILS,
							],
						], 'crm.deal.list')
					],
				],
				'enabled' => !$this->item->isNew(),
			];
		}

		if ($tabCode === static::TAB_NAME_INVOICES)
		{
			$tabInvoice = [
				'id' => static::TAB_NAME_INVOICES,
				'name' => \CCrmOwnerType::GetCategoryCaption(\CCrmOwnerType::Invoice),
				'loader' => [
					'serviceUrl' => '/bitrix/components/bitrix/crm.invoice.list/lazyload.ajax.php?&site='
						.SITE_ID
						.'&'
						.bitrix_sessid_get(),
					'componentData' => [
						'template' => '',
						'signedParameters' => \CCrmInstantEditorHelper::signComponentParams([
							'INVOICE_COUNT' => static::MAX_ENTITIES_IN_TAB,
							'INTERNAL_FILTER' => ['UF_'.$this->getEntityName().'_ID' => $this->item->getId()],
							'SUM_PAID_CURRENCY' => $this->item->getCurrencyId(),
							'GRID_ID_SUFFIX' => $this->getGuid(),
							'TAB_ID' => static::TAB_NAME_INVOICES,
							'ENABLE_TOOLBAR' => 'Y',
							'PRESERVE_HISTORY' => true,
							// compatible entity-specific event name
							'ADD_EVENT_NAME' => 'CrmCreateInvoiceFrom'
								. mb_convert_case($this->getEntityName(), MB_CASE_TITLE),
							'ANALYTICS' => [
								// we dont know where from this component was opened from - it could be anywhere on portal
								'c_section' => \Bitrix\Crm\Integration\Analytics\Dictionary::SECTION_QUOTE,
								'c_sub_section' => \Bitrix\Crm\Integration\Analytics\Dictionary::SUB_SECTION_DETAILS,
							],
						], 'crm.invoice.list'),
					],
				],
				'enabled' => !$this->item->isNew(),
			];

			$toolsManager = \Bitrix\Crm\Service\Container::getInstance()->getIntranetToolsManager();
			if (!$toolsManager->checkEntityTypeAvailability(\CCrmOwnerType::Invoice))
			{
				$availabilityLock = \Bitrix\Crm\Restriction\AvailabilityManager::getInstance()
					->getEntityTypeAvailabilityLock(\CCrmOwnerType::Invoice)
				;
				$tabInvoice['availabilityLock'] = $availabilityLock;
			}

			return $tabInvoice;
		}

		if ($tabCode === static::TAB_NAME_EVENT)
		{
				if (!\Bitrix\Crm\Service\Container::getInstance()->getUserPermissions()->event()->canRead())
				{
					return null;
				}
		}

		return parent::getDefaultTabInfoByCode($tabCode);
	}

	protected function getTabCodes(): array
	{
		$codes = parent::getTabCodes();

		$ownCodes = [
			static::TAB_NAME_DEALS => [],
		];

		if (\Bitrix\Crm\Settings\InvoiceSettings::getCurrent()->isOldInvoicesEnabled())
		{
			$ownCodes[static::TAB_NAME_INVOICES] = [];
		}

		return array_merge($codes, $ownCodes);
	}

	public function initializeEditorAdapter(): void
	{
		parent::initializeEditorAdapter();

		$this->convertFilesToAttachedObjectIfRequired($this->item);

		$additionalData = [];
		Tracking\UI\Details::prepareEntityData(
			$this->item->getEntityTypeId(),
			$this->item->getId(),
			$additionalData
		);
		foreach ($additionalData as $name => $value)
		{
			$this->editorAdapter->addEntityData($name, $value);
		}
		// The tags and the location are rendered by components of their own: a value the adapter leaves out for the
		// reader is not built at all.
		if (!$this->editorAdapter->isValueKeyClosed('UTM_VIEW_HTML'))
		{
			$this->editorAdapter->addEntityData('UTM_VIEW_HTML', EditorAdapter::getUtmEntityData($this->item));
		}
		$locationViewKey = Item\Quote::FIELD_NAME_LOCATION_ID . '_VIEW_HTML';
		if (!$this->editorAdapter->isValueKeyClosed($locationViewKey))
		{
			$locationString = CCrmLocations::getLocationStringByCode($this->item->getLocationId());
			if (empty($locationString))
			{
				$locationString = '';
			}
			$this->editorAdapter->addEntityData($locationViewKey, $locationString);
		}
		$locationEditKey = Item\Quote::FIELD_NAME_LOCATION_ID . '_EDIT_HTML';
		if (!$this->editorAdapter->isValueKeyClosed($locationEditKey))
		{
			$this->editorAdapter->addEntityData(
				$locationEditKey,
				EditorAdapter::getLocationFieldHtml(
					$this->item,
					Item\Quote::FIELD_NAME_LOCATION_ID
				)
			);
		}
		$isNumberUsed = \Bitrix\Crm\Settings\QuoteSettings::getCurrent()->isUseNumberInTitlePlaceholder();
		$this->editorAdapter->addEntityData('IS_USE_NUMBER_IN_TITLE_PLACEHOLDER', $isNumberUsed);
		// The script of the card builds the caption the way the heading is built (Item\Quote::getTitlePlaceholder()):
		// without a number or a date closed to the reader.
		$concealment = new LegacyRowConcealment();
		$isClosed = static fn (string $fieldName): bool => $isNumberUsed
			&& $concealment->isClosedInHeading(\CCrmOwnerType::Quote, null, $fieldName)
		;
		$this->editorAdapter
			->addEntityData('IS_NUMBER_CLOSED_IN_TITLE_PLACEHOLDER', $isClosed(Item\Quote::FIELD_NAME_NUMBER))
			->addEntityData('IS_BEGINDATE_CLOSED_IN_TITLE_PLACEHOLDER', $isClosed(Item::FIELD_NAME_BEGIN_DATE))
		;

		// The files are added past the filter of the adapter, so a block of the files hidden from the reader
		// takes them out here: neither the identifiers nor the files themselves reach the page.
		if ($this->editorAdapter->isSystemFieldUnavailable(EditorAdapter::FIELD_FILES))
		{
			return;
		}

		$storageElementIds = array_unique($this->item->getStorageElementIds() ?? []);
		$filesData = AttachedObjectService::loadFilesData(
			$storageElementIds,
			$this->item->getId(),
			\CCrmOwnerType::Quote
		);
		$this->editorAdapter
			->addEntityData(Item\Quote::FIELD_NAME_STORAGE_TYPE, $this->item->getStorageTypeId())
			->addEntityData(Item\Quote::FIELD_NAME_STORAGE_ELEMENTS, $storageElementIds)
			->addEntityData(static::FILES_DATA, $filesData)
		;
	}

	private function convertFilesToAttachedObjectIfRequired(Item\Quote $quote): void
	{
		StorageElementIdsToAttachedObject::getInstance()->convertStorageElements($quote);
	}

	public function createEmailAttachmentAction(int $paymentSystemId): ?array
	{
		$this->init();
		if ($this->getErrors())
		{
			return null;
		}

		$operation = new PrintOperation('quote', 'email_attachment', 'quote_details_attachment');

		return $operation->run(function () use ($operation, $paymentSystemId): ?array {
			$errorText = null;
			$fileId = \CCrmQuote::savePdf($this->item->getId(), $paymentSystemId, $errorText);
			$file = $fileId > 0 ? \CFile::GetFileArray($fileId) : false;
			if (!is_array($file) || (int)($file['ID'] ?? 0) <= 0)
			{
				$this->errorCollection[] = new Error('Error while saving file: '.$errorText);

				return null;
			}

			$storageTypeId = StorageType::getDefaultTypeID();
			$attachmentFileId = StorageManager::saveEmailAttachment($file, $storageTypeId);
			$fileInfo = $attachmentFileId > 0 ? StorageManager::getFileInfo($attachmentFileId, $storageTypeId) : null;
			if (!is_array($fileInfo) || (int)($fileInfo['ID'] ?? 0) <= 0)
			{
				$this->errorCollection[] = new Error('Error while saving file');

				return null;
			}

			$result = array_merge($fileInfo, ['STORAGE_TYPE_ID' => $storageTypeId]);
			$operation->complete();

			return $result;
		});
	}

	public function convertAction(int $entityTypeId, int $entityId, array $ANALYTICS = []): Response\Json
	{
		$analytics = $ANALYTICS;

		$this->arParams['ENTITY_TYPE_ID'] = $entityTypeId;
		$this->arParams['ENTITY_ID'] = $entityId;
		$this->init();
		if ($this->getErrors())
		{
			return $this->returnErrorJson();
		}

		$configJsParams = $this->request->getPost('CONFIG') ?? [];
		if (!empty($configJsParams))
		{
			$configs = ConversionManager::getConfigFromJavaScript($this->factory->getEntityTypeId(), $configJsParams);
			if ($configs)
			{
				$configs->save();
			}
		}
		else
		{
			$configs = ConversionManager::getConfig($this->factory->getEntityTypeId());
		}

		if (is_null($configs))
		{
			$this->errorCollection[] = new Error(Loc::getMessage('CRM_QUOTE_DETAILS_CONVERSION_NO_CONFIG_ERROR'));
			return $this->returnErrorJson();
		}

		$originUrl = $this->request->getPost('ORIGIN_URL') ?? '';
		$configs->setOriginUrl(new Uri($originUrl));

		$wereFieldsChecked = ($this->request->getPost('ENABLE_SYNCHRONIZATION') === 'Y');
		if (!$wereFieldsChecked)
		{
			$fieldNames = $this->getUserFieldNamesToSync($configs);
			if (!empty($fieldNames))
			{
				return $this->returnSyncRequiredJson($configs, $fieldNames);
			}
		}

		Container::getInstance()->getContext()->setAnalytics($analytics);

		$operation = $this->factory->getConversionOperation($this->item, $configs);
		$conversionResult = $operation->launch();
		if (!$conversionResult->isSuccess())
		{
			$this->errorCollection->add($conversionResult->getErrors());
		}

		return $this->returnResultJson($conversionResult);
	}

	protected function returnErrorJson(): Response\Json
	{
		return new Response\Json([
			'ERROR' => [
				'MESSAGE' => implode(PHP_EOL, $this->getErrorMessages()),
			]
		]);
	}

	protected function returnSyncRequiredJson(EntityConversionConfig $configs, array $fieldNames): Response\Json
	{
		return new Response\Json([
			'REQUIRED_ACTION' => [
				'NAME' => 'SYNCHRONIZE',
				'DATA' => [
					'CONFIG' => $configs->toJson(),
					'FIELD_NAMES' => $fieldNames,
				]
			]
		]);
	}

	protected function returnResultJson(\Bitrix\Crm\Service\Operation\ConversionResult $result): Response\Json
	{
		if ($result->getRedirectUrl())
		{
			return new Response\Json([
				'DATA' => [
					'URL' => $result->getRedirectUrl(),
					'IS_FINISHED' => $result->isConversionFinished() ? 'Y' : 'N',
				],
			]);
		}

		return $this->returnErrorJson();
	}

	protected function getUserFieldNamesToSync(EntityConversionConfig $config): array
	{
		$fieldNamesToSync = [];
		$userPermissions = Container::getInstance()->getUserPermissions();

		foreach ($config->getActiveItems() as $dstEntityTypeId => $configItem)
		{
			$dstFactory = Container::getInstance()->getFactory($dstEntityTypeId);
			if ($dstFactory && $dstFactory->isCategoriesSupported())
			{
				$initData = $configItem->getInitData();
				if (isset($initData['categoryId']) && $initData['categoryId'] !== '')
				{
					$categoryId = (int)$initData['categoryId'];
					$categoryId = $categoryId >= 0 ? $categoryId : null;
				}
				else
				{
					$categoryId = $dstFactory->getDefaultCategory()?->getId();
				}

				$canAddDestination =
					$categoryId !== null
					&& $userPermissions->entityType()->canAddItemsInCategory($dstEntityTypeId, $categoryId)
				;
			}
			else
			{
				$canAddDestination = $userPermissions->entityType()->canAddItems($dstEntityTypeId);
			}

			if (!$canAddDestination)
			{
				continue;
			}

			if (UserFieldSynchronizer::needForSynchronization($this->factory->getEntityTypeId(), $dstEntityTypeId))
			{
				$configItem->enableSynchronization(true);

				$fieldsToSync = UserFieldSynchronizer::getSynchronizationFields($this->factory->getEntityTypeId(), $dstEntityTypeId);
				foreach ($fieldsToSync as $field)
				{
					$fieldNamesToSync[] = UserFieldSynchronizer::getFieldLabel($field);
				}
			}
		}

		return $fieldNamesToSync;
	}

	protected function getTimelineHistoryStubMessage(): ?string
	{
		return $this->arParams['CRM_TIMELINE_HISTORY_STUB_MESSAGE']
			?? Loc::getMessage('CRM_QUOTE_DETAILS_TIMELINE_HISTORY_STUB_MSGVER_1');
	}

	public function prepareKanbanConfiguration(): array
	{
		$scheme = [];
		$scheme[] = [
			'name' => 'main',
			'title' => Loc::getMessage('CRM_QUOTE_DETAILS_SECTION_MAIN_MSGVER_1'),
			'type' => 'section',
			'elements' => [
				['name' => 'QUOTE_NUMBER'],
				['name' => 'TITLE'],
				['name' => 'OPPORTUNITY_WITH_CURRENCY'],
				['name' => 'MYCOMPANY_ID']
			]
		];
		$scheme[] = [
			'name' => 'additional',
			'title' => Loc::getMessage('CRM_QUOTE_DETAILS_SECTION_ADDITIONAL'),
			'type' => 'section',
			'elements' => []
		];
		return $scheme;
	}

	protected function getProductRowsFromParent(ItemIdentifier $identifier): array
	{
		if (!Container::getInstance()->getUserPermissions()->item()->canReadItemIdentifier($identifier))
		{
			return [];
		}

		return \CCrmProductRow::LoadRows(\CCrmOwnerTypeAbbr::ResolveByTypeID($identifier->getEntityTypeId()), $identifier->getEntityId());
	}

	protected function getParentEntityTypeIdsToLoadProducts(): array
	{
		return [
			\CCrmOwnerType::Lead => Item\Quote::FIELD_NAME_LEAD_ID,
			\CCrmOwnerType::Deal => Item\Quote::FIELD_NAME_DEAL_ID
		];
	}

	protected function getProductsData(): ?array
	{
		if ($this->item->isNew() && !$this->isCopyMode() && !$this->isConversionMode())
		{
			$parentFieldNamesToPassProducts = $this->getParentEntityTypeIdsToLoadProducts();
			foreach ($parentFieldNamesToPassProducts as $entityTypeId => $fieldName)
			{
				$entityId = $this->item->get($fieldName);
				if ($entityId > 0 && Container::getInstance()->getUserPermissions()->item()->canRead($entityTypeId, $entityId))
				{
					$parentRows = $this->getProductRowsFromParent(new ItemIdentifier($entityTypeId, $entityId));
					if (!empty($parentRows))
					{
						return $parentRows;
					}
				}
			}
		}

		return parent::getProductsData();
	}

	protected function fillParentFields(): void
	{
		parent::fillParentFields();

		$userPermissions = Container::getInstance()->getUserPermissions();

		$parentFieldNamesToPassProducts = $this->getParentEntityTypeIdsToLoadProducts();
		foreach ($parentFieldNamesToPassProducts as $parentEntityTypeId => $parentFieldName)
		{
			$entityId = $this->item->get($parentFieldName);
			if ($entityId <= 0)
			{
				continue;
			}

			if (!$userPermissions->item()->canRead($parentEntityTypeId, $entityId))
			{
				continue;
			}

			$parentIdentifier = new ItemIdentifier($parentEntityTypeId, $entityId);

			$factory = Container::getInstance()->getFactory($parentEntityTypeId);
			if (!$factory)
			{
				continue;
			}

			$fieldsToPass = array_filter(
				[
					Item::FIELD_NAME_CURRENCY_ID,
					Item::FIELD_NAME_COMPANY_ID,
					Item::FIELD_NAME_IS_MANUAL_OPPORTUNITY,
					Item::FIELD_NAME_OPPORTUNITY,
				],
				$factory->isFieldExists(...),
			);

			$item = $factory->getItem(
				$entityId,
				$fieldsToPass,
			);

			if (!$item)
			{
				continue;
			}

			foreach ($fieldsToPass as $fieldName)
			{
				$value = $item->get($fieldName);
				if ($value)
				{
					$this->item->set($fieldName, $value);
				}
			}

			$parentRows = $this->getProductRowsFromParent($parentIdentifier);
			if (!empty($parentRows))
			{
				$this->item->setProductRowsFromArrays($parentRows);
				$productRows = $this->item->getProductRows();
				if ($productRows && !$this->item->getIsManualOpportunity())
				{
					$this->item->set(
						Item::FIELD_NAME_OPPORTUNITY,
						Container::getInstance()->getAccounting()->calculateByItem($this->item)->getPrice()
					);
				}
			}

			$contactRelation = Container::getInstance()->getRelationManager()->getRelation(new RelationIdentifier(
				\CCrmOwnerType::Contact,
				$parentEntityTypeId
			));
			if ($contactRelation)
			{
				$contactIds = [];
				$contactIdentifiers = $contactRelation->getParentElements($parentIdentifier);
				foreach ($contactIdentifiers as $contactIdentifier)
				{
					$contactIds[] = $contactIdentifier->getEntityId();
				}
				if (!empty($contactIds))
				{
					$bindings = \Bitrix\Crm\Binding\EntityBinding::prepareEntityBindings(
						\CCrmOwnerType::Contact,
						$contactIds
					);
					$this->item->bindContacts($bindings);
				}
			}

			// fill only from one parent
			return;
		}
	}

	public function saveAction(array $data): ?array
	{
		Container::getInstance()->getContext()->setAnalytics($data['ANALYTICS'] ?? []);

		$data = $this->calculateDefaultDataValues($data);

		return parent::saveAction($data);
	}

	protected function processItemFieldValues(array $data): array
	{
		if ($this->isCopyMode())
		{
			$sourceQuote = $this->getCopiedItemFrom();
			if (!$sourceQuote instanceof Item\Quote)
			{
				$this->errorCollection[] = new Error(Loc::getMessage('CRM_COMMON_ERROR_ACCESS_DENIED'));

				return [];
			}

			$isDealDropped = false;
			if (!array_key_exists(Item\Quote::FIELD_NAME_DEAL_ID, $data))
			{
				$dealId = $sourceQuote->getDealId();
				if ($dealId > 0)
				{
					$deal = Container::getInstance()->getFactory(\CCrmOwnerType::Deal)?->getItem(
						$dealId,
						[Item::FIELD_NAME_ID],
					);
					if (
						$deal === null
						|| !$this->userPermissionsService->item()->canRead(\CCrmOwnerType::Deal, $dealId)
					)
					{
						// A deal hidden from the user is answered the same, readable or not: the copy goes
						// without a deal he may not read, and the refusal would tell him the hidden value.
						$hiddenNames = EditorAdapter::getUnavailableSystemFieldNames(\CCrmOwnerType::Quote, null);
						if (!in_array(Item\Quote::FIELD_NAME_DEAL_ID, $hiddenNames, true))
						{
							$this->errorCollection[] = new Error(Loc::getMessage('CRM_COMMON_ERROR_ACCESS_DENIED'));

							return [];
						}
						$isDealDropped = true;
					}
					else
					{
						$data[Item\Quote::FIELD_NAME_DEAL_ID] = $dealId;
					}
				}
			}

			$setData = parent::processItemFieldValues($data);
			if ($isDealDropped && $setData !== [])
			{
				$setData[Item\Quote::FIELD_NAME_DEAL_ID] = 0;
			}

			return $setData;
		}

		return parent::processItemFieldValues($data);
	}


	private function calculateDefaultDataValues(array $data): array
	{
		$deadlineStage = $data['DEADLINE_STAGE'] ?? '';
		$viewMode = $data['VIEW_MODE'] ?? '';
		$isNew = (int) $this->arParams['ENTITY_ID'] === 0;
		if (
			$isNew &&
			$viewMode === ViewMode::MODE_DEADLINES &&
			!empty($deadlineStage)
		)
		{
			$data = (new DeadlinesStageManager($this->getEntityTypeID()))
				->fillDeadlinesDefaultValues($data, $deadlineStage);
		}
		return $data;
	}

	protected function getExtras(): array
	{
		$extras = parent::getExtras();

		$extras['ANALYTICS'] = [
			'c_section' => \Bitrix\Crm\Integration\Analytics\Dictionary::SECTION_QUOTE,
			'c_sub_section' => \Bitrix\Crm\Integration\Analytics\Dictionary::SUB_SECTION_DETAILS,
		];

		return $extras;
	}

	protected function isReadOnly(): bool
	{
		$isForcedReadOnly = $this->request->get('FORCE_READONLY') === 'Y';

		return $isForcedReadOnly || parent::isReadOnly();
	}
}
