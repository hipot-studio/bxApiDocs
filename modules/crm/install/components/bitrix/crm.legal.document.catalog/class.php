<?php

declare(strict_types=1);

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Public\Entity\LegalRegistry\CatalogFields;
use Bitrix\Crm\V2\Public\Provider\LegalRegistry\CatalogProvider;
use Bitrix\Crm\V2\Public\Provider\LegalRegistry\ExportProvider;
use Bitrix\Crm\WebForm\Manager;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Uri;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CrmLegalDocumentCatalogComponent extends CBitrixComponent
{
	public function executeComponent(): void
	{
		if (!Loader::includeModule('crm')) { return; }
		$userId = $this->currentUserId();
		if (!(new CatalogProvider())->getSchemaAccess($userId)->isSuccess()) { return; }
		$base = Manager::getUrl();
		if (!is_string($base) || !str_starts_with($base, '/') || str_starts_with($base, '//')) { return; }
		$this->arResult = [
			'CAN_READ' => true,
			'CAN_EDIT' => Container::getInstance()->getUserPermissions($userId)->webForm()->canEdit(),
			'CARD_URL' => (string)(new Uri($base))->addParams(['legal_document' => 'card']),
			'EXPORT' => $this->prepareExport($userId),
		];
		$this->IncludeComponentTemplate();
	}

	private function prepareExport(int $userId): ?array
	{
		try
		{
			$keys = array_merge(array_keys(CatalogFields::getDefinitions()), ['status', 'permittedFormsCount']);
			$preview = (new ExportProvider())->preview($userId, [
				'list' => 'catalog', 'scope' => 'filter', 'filters' => [], 'selectedIds' => [],
				'fieldMode' => 'all', 'fields' => [], 'format' => 'csv', 'order' => ['id' => 'ASC'],
			]);
			if (!$preview->isSuccess() || !Loader::includeModule('ui'))
			{
				return null;
			}
			Loc::loadMessages(__DIR__ . '/../../../js/crm/legal-document/config.php');
			Loc::loadMessages(__FILE__);
			$fields = [];
			foreach ($keys as $key)
			{
				$label = match ($key) {
					'status' => 'CRM_LEGAL_DOCUMENT_STATUS',
					'permittedFormsCount' => 'CRM_LEGAL_DOCUMENT_IN_FORMS',
					'expiryPeriodAmount' => 'CRM_LEGAL_DOCUMENT_FIELD_EXPIRY_RULE',
					default => 'CRM_LEGAL_DOCUMENT_FIELD_'
						. strtoupper((string)preg_replace('/([a-z])([A-Z])/', '$1_$2', $key)),
				};
				$fields[$key] = Loc::getMessage($label) ?? $key;
			}
			$triggerId = 'crm-legal-catalog-export-' . bin2hex(random_bytes(6));
			$button = new \Bitrix\UI\Buttons\Button([
				'id' => $triggerId,
				'text' => Loc::getMessage('CRM_LEGAL_DOCUMENT_CATALOG_EXPORT'),
				'color' => \Bitrix\UI\Buttons\Color::LIGHT_BORDER,
			]);
			$button->addAttribute('id', $triggerId);
			\Bitrix\UI\Toolbar\Facade\Toolbar::addButton($button, \Bitrix\UI\Toolbar\ButtonLocation::AFTER_TITLE);

			return ['triggerId' => $triggerId, 'fields' => $fields];
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	protected function currentUserId(): int
	{
		$user = $GLOBALS['USER'] ?? null;

		return $user instanceof CUser ? (int)$user->GetID() : 0;
	}
}
