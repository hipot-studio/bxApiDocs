<?php

namespace Bitrix\Crm\Component\EntityDetails\CardView;

use Bitrix\Crm\Automation;
use Bitrix\Crm\Component\EntityDetails\FactoryBased;
use Bitrix\Crm\Component\EntityDetails\TimelineMenuBar\ComponentParams;
use Bitrix\Crm\Integration\UI\EntityEditor\SupportsEditorProvider;
use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\SystemException;
use CBitrixComponent;
use CCrmOwnerType;

final class LayoutBuilder
{
	public const PART_EDITOR = 'editor';
	public const PART_STAGES = 'stages';
	public const PART_TABS = 'tabs';
	public const PART_MENUBAR = 'menubar';

	private const EDITOR_COMPONENT = 'bitrix:crm.entity.editor';
	private const PROGRESS_BAR_COMPONENT = 'bitrix:crm.entity.progressbar';
	private const MENU_BAR_COMPONENT = 'bitrix:crm.timeline.menubar';
	// the GUID crm.timeline gives its menu when the card names none
	private const DEFAULT_MENU_BAR_ID = 'timeline';
	private const AUTOMATION_TAB_ID = 'tab_automation';

	private ?SupportsEditorProvider $detailsComponent = null;
	private ?array $editorConfig = null;

	public function __construct(
		private readonly Item $item,
		private readonly int $userId,
	)
	{
	}

	public static function buildEditorParams(array $editorConfig, array $detailsParams): array
	{
		return array_merge(
			$editorConfig,
			[
				'ENTITY_TYPE_ID' => $detailsParams['ENTITY_TYPE_ID'],
				'ENTITY_ID' => $detailsParams['ENTITY_ID'],
				'EXTRAS' => $detailsParams['EXTRAS'],
				'READ_ONLY' => $detailsParams['READ_ONLY'],
				'INITIAL_MODE' => $detailsParams['INITIAL_MODE'],
				'DETAIL_MANAGER_ID' => $detailsParams['GUID'],
				'MODULE_ID' => 'crm',
				'MESSAGES' => $detailsParams['MESSAGES'],
				'ENABLE_PAGE_TITLE_CONTROLS_VIA_TOOLBAR' => true,
			],
		);
	}

	/**
	 * @param string[] $parts
	 * @param string[] $tabIds
	 */
	public function build(array $parts, array $tabIds, ?string $menuBarId): array
	{
		$editorResult = in_array(self::PART_EDITOR, $parts, true) ? $this->getEditorResult() : null;
		$view = $this->getView($editorResult);

		$layout = [
			'view' => $view->toArray(),
			'pullTag' => $view->getPullTag(),
		];

		if ($editorResult !== null)
		{
			$layout[self::PART_EDITOR] = $this->getEditorPart($editorResult);
		}

		$fragments = [];

		if (in_array(self::PART_STAGES, $parts, true))
		{
			$stages = $this->getStagesPart();
			if ($stages !== null)
			{
				$layout[self::PART_STAGES] = $stages;
				if (array_key_exists('fragment', $stages))
				{
					$fragments[self::PART_STAGES] = [self::PROGRESS_BAR_COMPONENT, $this->getProgressBarParams()];
				}
			}
		}

		if (in_array(self::PART_TABS, $parts, true))
		{
			$layout[self::PART_TABS] = $this->getTabsPart($tabIds, $view);
		}

		if (in_array(self::PART_MENUBAR, $parts, true))
		{
			$menuBarId ??= self::DEFAULT_MENU_BAR_ID;
			// the id goes to the markup and the scripts of the menu as is
			if (preg_match('/^[a-z0-9_-]+$/iD', $menuBarId) === 1)
			{
				$fragments[self::PART_MENUBAR] = [self::MENU_BAR_COMPONENT, $this->getMenuBarParams($menuBarId, $view)];
			}
		}

		foreach (Fragment::renderAll($fragments) as $part => $fragment)
		{
			if ($part === self::PART_STAGES)
			{
				$layout[self::PART_STAGES]['fragment'] = $fragment;
			}
			else
			{
				$layout[$part] = $fragment;
			}
		}

		return $layout;
	}

	private function getView(?array $editorResult): ViewKey
	{
		if ($editorResult !== null)
		{
			$view = ViewKey::fromConfigId((string)($editorResult['CONFIG_ID'] ?? ''));
			if ($view !== null)
			{
				return $view->withScope(
					(string)($editorResult['ENTITY_CONFIG_SCOPE'] ?? ''),
					(int)($editorResult['USER_SCOPE_ID'] ?? 0),
				);
			}
		}

		return ViewKey::forItem($this->item->getEntityTypeId(), $this->getCategoryId(), $this->userId);
	}

	private function getEditorResult(): array
	{
		global $APPLICATION;

		$editorConfig = $this->getEditorConfig();
		$params = self::buildEditorParams($editorConfig, $this->getDetailsParams($editorConfig));

		ob_start();
		try
		{
			$result = $APPLICATION->IncludeComponent(
				self::EDITOR_COMPONENT,
				'',
				array_merge($params, ['SKIP_TEMPLATE' => true]),
			);
		}
		finally
		{
			ob_end_clean();
		}

		if (!is_array($result))
		{
			throw new SystemException('The editor of the card is not built');
		}

		return $result;
	}

	private function getEditorPart(array $result): array
	{
		return [
			'configId' => $result['CONFIG_ID'],
			'config' => $result['ENTITY_CONFIG'],
			'scheme' => $result['ENTITY_SCHEME'],
			'availableFields' => $result['ENTITY_AVAILABLE_FIELDS'],
			'scope' => $result['ENTITY_CONFIG_SCOPE'],
			'userScopes' => $result['USER_SCOPES'],
			'userScopeId' => (string)$result['USER_SCOPE_ID'],
			'enableScopeToggle' => (bool)$result['ENABLE_CONFIG_SCOPE_TOGGLE'],
			'canUpdatePersonalConfiguration' => (bool)$result['CAN_UPDATE_PERSONAL_CONFIGURATION'],
			'canUpdateCommonConfiguration' => (bool)$result['CAN_UPDATE_COMMON_CONFIGURATION'],
			'options' => $result['ENTITY_CONFIG_OPTIONS'],
			'categoryName' => $result['ENTITY_CONFIG_CATEGORY_NAME'],
			'signedParams' => $result['ENTITY_CONFIG_SIGNED_PARAMS'],
			'entityData' => $result['PREPARED_ENTITY_DATA'],
			'additionalFieldsData' => $result['ADDITIONAL_FIELDS_DATA'],
			'attributeConfig' => $result['ATTRIBUTE_CONFIG'],
			'context' => $result['CONTEXT'],
			'ajaxData' => $result['COMPONENT_AJAX_DATA'],
			'readOnly' => (bool)$result['READ_ONLY'],
		];
	}

	private function getStagesPart(): ?array
	{
		$component = $this->getDetailsComponent();

		if ($component instanceof FactoryBased)
		{
			$factory = Container::getInstance()->getFactory($this->item->getEntityTypeId());

			return $factory && ($factory->isStagesEnabled() || $factory->isCategoriesEnabled())
				? $component->getCardViewStagesData()
				: null
			;
		}

		if (
			$this->item->getEntityTypeId() === CCrmOwnerType::Deal
			&& method_exists($component, 'getCategoryChangerParams')
		)
		{
			return [
				'kind' => 'progressbar',
				// rendered with the other fragments of the layout
				'fragment' => null,
				'categoryChanger' => $component->getCategoryChangerParams(),
			];
		}

		return null;
	}

	// mirrors the progress bar params of crm.entity.details for a deal
	private function getProgressBarParams(): array
	{
		$editorConfig = $this->getEditorConfig();
		$isReadOnly = ($editorConfig['READ_ONLY'] ?? false) === true;

		return [
			'ENTITY_TYPE_ID' => $this->getDetailsEntityTypeId(),
			'ENTITY_ID' => $this->item->getId(),
			'EXTRAS' => $editorConfig['EXTRAS'] ?? ['CATEGORY_ID' => $this->getCategoryId()],
			'CAN_CONVERT' => false,
			'CONVERSION_TYPE_ID' => 0,
			'CONVERSION_SCHEME' => [],
			'CONVERTER_ID' => null,
			'READ_ONLY' => $isReadOnly,
			'ENTITY_EDITOR_GUID' => $editorConfig['GUID'] ?? '',
		];
	}

	private function getMenuBarParams(string $menuBarId, ViewKey $view): array
	{
		$editorConfig = $this->getEditorConfig();

		return ComponentParams::build(
			$this->getDetailsEntityTypeId(),
			$this->item->getId(),
			$this->getCategoryId(),
			$view->getScope(),
			$menuBarId,
			($editorConfig['READ_ONLY'] ?? false) === true,
			$editorConfig['EXTRAS'] ?? [],
		);
	}

	/**
	 * @param string[] $tabIds
	 */
	private function getTabsPart(array $tabIds, ViewKey $view): array
	{
		$order = TabOrder::apply($tabIds, $view, $this->userId);

		$context = [];
		if (in_array(self::AUTOMATION_TAB_ID, $order, true))
		{
			$url = $this->getAutomationTabUrl();
			if ($url !== null)
			{
				$context[self::AUTOMATION_TAB_ID] = ['url' => $url];
			}
		}

		return [
			'order' => $order,
			'context' => $context,
		];
	}

	private function getAutomationTabUrl(): ?string
	{
		$entityTypeId = $this->item->getEntityTypeId();
		if (
			!Automation\Factory::isAutomationAvailable($entityTypeId)
			|| !Container::getInstance()->getIntranetToolsManager()->checkRobotsAvailability()
		)
		{
			return null;
		}

		return (string)Container::getInstance()->getRouter()
			->getAutomationUrl($entityTypeId, $this->getCategoryId())
			->addParams(['id' => $this->item->getId()])
		;
	}

	private function getDetailsParams(array $editorConfig): array
	{
		return [
			'ENTITY_TYPE_ID' => $this->getDetailsEntityTypeId(),
			'ENTITY_ID' => $editorConfig['ENTITY_ID'] ?? $this->item->getId(),
			'EXTRAS' => $editorConfig['EXTRAS'] ?? [],
			'READ_ONLY' => ($editorConfig['READ_ONLY'] ?? false) === true,
			'INITIAL_MODE' => $editorConfig['INITIAL_MODE'] ?? '',
			// the details component names its editor after itself
			'GUID' => preg_replace('/_editor$/', '', (string)($editorConfig['GUID'] ?? '')),
			'MESSAGES' => [],
		];
	}

	private function getDetailsEntityTypeId(): int
	{
		$entityTypeId = $this->item->getEntityTypeId();
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($entityTypeId === CCrmOwnerType::Deal && $factory?->isRecurringEnabled() && $this->item->getIsRecurring())
		{
			return CCrmOwnerType::DealRecurring;
		}

		return $entityTypeId;
	}

	private function getEditorConfig(): array
	{
		$this->editorConfig ??= $this->getDetailsComponent()->getEditorConfig();

		return $this->editorConfig;
	}

	// initialized the way the editor provider does it
	private function getDetailsComponent(): SupportsEditorProvider
	{
		if ($this->detailsComponent !== null)
		{
			return $this->detailsComponent;
		}

		$componentName = Container::getInstance()->getRouter()->getItemDetailComponentName(
			$this->item->getEntityTypeId(),
		);
		if ($componentName === null)
		{
			throw new SystemException('The card of this entity type has no details component');
		}

		$componentClass = CBitrixComponent::includeComponentClass($componentName);
		/** @var CBitrixComponent&SupportsEditorProvider $component */
		$component = new $componentClass();
		$component->initComponent($componentName);
		$component->initializeParams([
			'ENTITY_TYPE_ID' => $this->item->getEntityTypeId(),
			'ENTITY_ID' => $this->item->getId(),
			'CATEGORY_ID' => $this->getCategoryId(),
		]);
		$component->setEntityId($this->item->getId());
		if ($component instanceof FactoryBased)
		{
			// initializeEditorData() without the editor adapter of a component that has not found the item
			$component->init();
			$errors = $component->getErrors();
			if (!empty($errors))
			{
				throw new SystemException(
					'The details component of the card is not initialized: ' . $errors[0]->getMessage(),
				);
			}
			$component->initializeEditorAdapter();
		}
		else
		{
			$component->initializeEditorData();
		}

		$this->detailsComponent = $component;

		return $this->detailsComponent;
	}

	private function getCategoryId(): int
	{
		return (int)($this->item->getCategoryId() ?? 0);
	}
}
