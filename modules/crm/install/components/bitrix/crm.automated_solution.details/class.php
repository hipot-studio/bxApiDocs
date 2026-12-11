<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Crm\AutomatedSolution\Support\Address;
use Bitrix\Crm\Component\Base;
use Bitrix\Crm\Feature;
use Bitrix\Crm\Feature\AutomatedSolutionVibe;
use Bitrix\Crm\Integration\Landing\Vibe\VibeRepository;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\UI\Toolbar;
use Bitrix\UI\Buttons;

if (!Loader::includeModule('crm'))
{
	return;
}

class CrmAutomatedSolutionDetailsComponent extends Base
{
	private const TAB_IDS = [
		'common',
		'types',
	];

	private ?array $automatedSolution = null;

	public function onPrepareComponentParams($arParams)
	{
		$this->fillParameterFromRequest('id', $arParams);
		$this->fillParameterFromRequest('activeTabId', $arParams);

		return parent::onPrepareComponentParams($arParams);
	}

	protected function init(): void
	{
		parent::init();

		if ($this->getErrors())
		{
			return;
		}

		$id = (int)($this->arParams['id'] ?? null);
		$canEdit = $this->userPermissions->automatedSolution()->canEdit($id);

		if ($id === 0 && !$canEdit)
		{
			$this->addError(\Bitrix\Crm\Controller\ErrorCode::getAccessDeniedError());

			return;
		}

		$this->arResult['readOnly'] = !$canEdit;

		if ($id > 0)
		{
			$manager = Container::getInstance()->getAutomatedSolutionManager();

			$this->automatedSolution = $manager->getAutomatedSolution($id);
			if ($this->automatedSolution === null)
			{
				$this->addError(\Bitrix\Crm\Controller\ErrorCode::getNotFoundError());
			}
		}
	}

	public function executeComponent()
	{
		$this->init();

		if($this->getErrors())
		{
			$this->includeComponentTemplate();
			return;
		}

		$isHubTemplate = \Bitrix\Crm\Feature::enabled(\Bitrix\Crm\Feature\SmartProcessCrmHub::class);

		$this->arResult['isNew'] = $this->automatedSolution === null;
		$this->arResult['state'] = $this->prepareVuexState($isHubTemplate);

		$this->arResult['activeTabId'] = $this->arParams['activeTabId'] ?? null;
		if (!in_array($this->arResult['activeTabId'], self::TAB_IDS, true))
		{
			$this->arResult['activeTabId'] = current(self::TAB_IDS);
		}

		if ($isHubTemplate)
		{
			$this->setTemplateName('hub');
		}

		$this->includeComponentTemplate();
	}

	private function prepareVuexState(bool $isHubTemplate): array
	{
		$permissions = [
			'canMoveSmartProcessFromCrm' => $this->userPermissions->isCrmAdmin(),
			'canMoveSmartProcessFromAnotherAutomatedSolution' => $this->userPermissions->automatedSolution()->canEdit(),
		];
		$vibeState = $this->prepareVibeState();
		// the version capability only, the right to edit is the readOnly flag
		$isAddressEditingSupported = Address::isEditingSupported();

		if (!$this->automatedSolution)
		{
			return [
				'automatedSolution' => [],
				'dynamicTypesTitles' => [],
				...$vibeState,
				'readOnly' => $this->arResult['readOnly'],
				'permissions' => $permissions,
				'isPermissionsLayoutV2Enabled' => true,
				'intranetCustomSectionUrl' => null,
				'isAddressEditingSupported' => $isAddressEditingSupported,
			];
		}

		return [
			'automatedSolution' => [
				...Container::getInstance()->getAutomatedSolutionConverter()->toJson($this->automatedSolution),
				'code' => $this->automatedSolution['CODE'] ?? null,
			],
			'dynamicTypesTitles' => $this->getTitlesOfDynamicTypes([
				...$this->automatedSolution['TYPE_IDS'],
				...($this->automatedSolution['ADDITIONAL_TYPE_IDS'] ?? []),
			]),
			...$vibeState,
			'readOnly' => $this->arResult['readOnly'],
			'permissions' => $permissions,
			'isPermissionsLayoutV2Enabled' => true,
			// Only the hub passport shows the address, so .default does not load intranet sections for it.
			'intranetCustomSectionUrl' => $isHubTemplate ? $this->resolveCustomSectionUrl() : null,
			'isAddressEditingSupported' => $isAddressEditingSupported,
		];
	}

	// Адрес кастом-раздела, в котором живёт это ЦРМ. IntranetManager статический — сервиса
	// getIntranetManager() в Container нет. Название раздела не годится: Update.php синхронно пишет
	// в него TITLE решения, то есть оно дословно повторило бы заголовок паспорта (D-04).
	private function resolveCustomSectionUrl(): ?string
	{
		$sectionId = (int)($this->automatedSolution['INTRANET_CUSTOM_SECTION_ID'] ?? 0);
		if ($sectionId <= 0)
		{
			return null;
		}

		$sections = \Bitrix\Crm\Integration\IntranetManager::getCustomSections();
		if (!is_array($sections))
		{
			return null;
		}

		foreach ($sections as $section)
		{
			if ($section->getId() === $sectionId)
			{
				$url = \Bitrix\Crm\Integration\IntranetManager::getUrlForCustomSection($section);

				return $url ? $url->getUri() : null;
			}
		}

		return null;
	}

	private function prepareVibeState(): array
	{
		$isVibeFeatureEnabled = Feature::enabled(AutomatedSolutionVibe::class);

		return [
			'isVibeFeatureEnabled' => $isVibeFeatureEnabled,
			'isVibeAvailable' => $isVibeFeatureEnabled && VibeRepository::isVibeAvailable(),
		];
	}

	private function getTitlesOfDynamicTypes(array $typeIds): array
	{
		$types = Container::getInstance()->getDynamicTypesMap()->load([
			'isLoadStages' => false,
			'isLoadCategories' => false,
		])->getBunchOfTypesByIds($typeIds);

		$result = [];
		foreach ($types as $type)
		{
			$result[$type->getId()] = $type->getTitle();
		}

		return $result;
	}

	protected function getToolbarParameters(): array
	{
		$params = parent::getToolbarParameters();

		Container::getInstance()->getLocalization()->loadMessages();

		$params['buttons'][Toolbar\ButtonLocation::RIGHT][] = new Buttons\Button([
			'color' => Buttons\Color::LIGHT_BORDER,
			'text' => Loc::getMessage('CRM_COMMON_HELP'),
			'onclick' => new Buttons\JsCode('BX.Crm.Router.openHelper(null, 18913896);'),
		]);

		return $params;
	}
}
