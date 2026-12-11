<?php

if(!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED!==true)die();

use Bitrix\Crm\Component\EntityDetails\FactoryBased;
use Bitrix\Crm\Integration\UI\EntityEditor\DefaultEntityConfig\SmartInvoiceDefaultEntityConfig;
use Bitrix\Crm\Item;
use Bitrix\Crm\Kanban\Entity\Deadlines\DeadlinesStageManager;
use Bitrix\Crm\Kanban\ViewMode;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\EditorAdapter;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyRowConcealment;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

Loader::includeModule('crm');

class CrmSmartInvoiceDetailsComponent extends FactoryBased
{
	public function getEntityTypeID(): int
	{
		return \CCrmOwnerType::SmartInvoice;
	}

	public function onPrepareComponentParams($arParams): array
	{
		$arParams['ENTITY_TYPE_ID'] = CCrmOwnerType::SmartInvoice;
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


		if($this->getErrors())
		{
			$this->includeComponentTemplate();
			return;
		}

		if ($this->isPreviewItemBeforeCopyMode())
		{
			$this->item->unset(Item\SmartInvoice::FIELD_NAME_ACCOUNT_NUMBER);
		}

		$this->executeBaseLogic();

		$this->setBizprocStarterConfig();

		$this->includeComponentTemplate();
	}

	public function getEditorEntityConfig(): array
	{
		$userFieldNames = array_keys($this->prepareEntityUserFields());

		return (new SmartInvoiceDefaultEntityConfig($userFieldNames))->get();
	}

	protected function getTimelineHistoryStubMessage(): ?string
	{
		return Loc::getMessage('CRM_INVOICE_DETAILS_COMPONENT_TIMELINE_HISTORY_STUB');
	}

	protected function getTitle(): string
	{
		if ($this->isPreviewItemBeforeCopyMode())
		{
			return (string)Loc::getMessage('CRM_INVOICE_DETAILS_COMPONENT_TITLE_COPY');
		}

		if($this->isNewItem())
		{
			return (string)Loc::getMessage('CRM_INVOICE_DETAILS_COMPONENT_TITLE_NEW');
		}

		return (string)$this->item->getHeading();
	}

	public function getInlineEditorEntityConfig(): array
	{
		$sections = [];
		$sections[] = [
			'name' => 'main',
			'title' => SmartInvoiceDefaultEntityConfig::getMainSectionTitle(),
			'type' => 'section',
			'elements' => [
				['name' => EditorAdapter::FIELD_OPPORTUNITY],
				['name' => Item::FIELD_NAME_BEGIN_DATE],
				['name' => Item::FIELD_NAME_CLOSE_DATE],
				['name' => Item\SmartInvoice::FIELD_NAME_ASSIGNED],
				['name' => Item\SmartInvoice::FIELD_NAME_MYCOMPANY_ID],
				['name' => EditorAdapter::FIELD_CLIENT],
			],
		];

		return $sections;
	}

	public function initializeEditorAdapter(): void
	{
		parent::initializeEditorAdapter();

		// The location is rendered by components of its own: a value the adapter leaves out for the reader is not
		// built at all.
		$locationViewKey = Item::FIELD_NAME_LOCATION_ID . '_VIEW_HTML';
		if (!$this->editorAdapter->isValueKeyClosed($locationViewKey))
		{
			$locationString = CCrmLocations::getLocationStringByCode($this->item->getLocationId());
			if (empty($locationString))
			{
				$locationString = '';
			}
			$this->editorAdapter->addEntityData($locationViewKey, $locationString);
		}
		$locationEditKey = Item::FIELD_NAME_LOCATION_ID . '_EDIT_HTML';
		if (!$this->editorAdapter->isValueKeyClosed($locationEditKey))
		{
			$this->editorAdapter->addEntityData(
				$locationEditKey,
				EditorAdapter::getLocationFieldHtml(
					$this->item,
					Item::FIELD_NAME_LOCATION_ID
				)
			);
		}
		$isNumberUsed = \Bitrix\Crm\Settings\InvoiceSettings::getCurrent()->isUseNumberInTitlePlaceholder();
		$this->editorAdapter->addEntityData('IS_USE_NUMBER_IN_TITLE_PLACEHOLDER', $isNumberUsed);
		// The script of the card builds the caption the way the heading is built
		// (Item\SmartInvoice::getTitlePlaceholder()): without a number or a date closed to the reader.
		$concealment = new LegacyRowConcealment();
		$isClosed = fn (string $fieldName): bool => $isNumberUsed && $concealment->isClosedInHeading(
			$this->item->getEntityTypeId(),
			$this->item->getCategoryId(),
			$fieldName,
		);
		$this->editorAdapter
			->addEntityData(
				'IS_NUMBER_CLOSED_IN_TITLE_PLACEHOLDER',
				$isClosed(Item\SmartInvoice::FIELD_NAME_ACCOUNT_NUMBER),
			)
			->addEntityData('IS_BEGINDATE_CLOSED_IN_TITLE_PLACEHOLDER', $isClosed(Item::FIELD_NAME_BEGIN_DATE))
		;
	}

	protected function getTabCodes(): array
	{
		$tabCodes = parent::getTabCodes();

		if (!CCrmSaleHelper::isWithOrdersMode())
		{
			unset($tabCodes['tab_order']);
		}

		return $tabCodes;
	}

	public function saveAction(array $data): ?array
	{
		$data = $this->calculateDefaultDataValues($data);

		Container::getInstance()->getContext()->setAnalytics($data['ANALYTICS'] ?? []);

		$result = parent::saveAction($data);

		return $result;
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

	public function isNewItem(): bool
	{
		return $this->item->isNew();
	}

	protected function getExtras(): array
	{
		$extras = parent::getExtras();

		$extras['ANALYTICS'] = [
			'c_section' => \Bitrix\Crm\Integration\Analytics\Dictionary::SECTION_SMART_INVOICE,
			'c_sub_section' => \Bitrix\Crm\Integration\Analytics\Dictionary::SUB_SECTION_DETAILS,
		];

		return $extras;
	}
}
