<?php

namespace Bitrix\BizprocMobile;

use Bitrix\Intranet\Settings\Tools\ToolsManager;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Mobile\Context;
use Bitrix\Mobile\Tab\Tabable;
use Bitrix\Mobile\Tab\Utils;
use Bitrix\MobileApp\Janative\Manager;

class BizpocTab implements Tabable
{
	private const INITIAL_COMPONENT = 'bizproc:tab';

	/** @var Context $context */
	private $context;

	public function isAvailable(): bool
	{
		if (!Loader::includeModule('bizproc') || !Loader::includeModule('bizprocmobile'))
		{
			return false;
		}

		if (Loader::includeModule('extranet') && !\CExtranet::isIntranetUser())
		{
			return false;
		}

		return $this->isToolAvailable('bizproc') && \CBPRuntime::isFeatureEnabled();
	}

	private function isToolAvailable(string $toolId): bool
	{
		if (Loader::includeModule('intranet'))
		{
			return ToolsManager::getInstance()->checkAvailabilityByToolId($toolId);
		}

		return true;
	}

	public function getData(): ?array
	{
		if (!$this->isAvailable())
		{
			return null;
		}

		return [
			'id' => $this->getId(),
			'sort' => $this->defaultSortValue(),
			'imageName' => $this->getIconId(),
			'badgeCode' => 'bp_tasks',
			'component' => $this->getComponentParams(),
		];
	}

	private function getComponentParams(bool $fromAvaMenu = false): array
	{
		return [
			'name' => 'JSStackComponent',
			'title' => $this->getTitle(),
			'componentCode' => self::INITIAL_COMPONENT,
			'scriptPath' => Manager::getComponentPath(self::INITIAL_COMPONENT),
			'rootWidget' => [
				'name' => 'layout',
				'settings' => [
					'objectName' => 'layout',
					'useLargeTitleMode' => true,
				],
			],
			'params' => [
				'analyticsSection' => $fromAvaMenu ? 'ava_menu' : 'bottom_menu',
			],
		];
	}

	public function shouldShowInMenu(): bool
	{
		return $this->isAvailable();
	}

	public function getMenuData(): ?array
	{
		$counterId = (
			$this->isAvailable() && class_exists('\Bitrix\Bizproc\Workflow\WorkflowUserCounters')
				? 'bp_workflow'
				: 'bp_tasks'
		);

		return [
			'id' => $this->getId(),
			'section_code' => 'bizproc',
			'title' => $this->getTitle(),
			'useLetterImage' => true,
			'color' => '#00ace3',
			'imageUrl' => 'favorite/icon-bp.png',
			'imageName' => $this->getIconId(),
			'params' => [
				'onclick' => Utils::getComponentJSCode($this->getComponentParams(true)),
				'counter' => $counterId,
			],
		];
	}

	public function canBeRemoved(): bool
	{
		return true;
	}

	public function defaultSortValue(): int
	{
		return 510;
	}

	public function canChangeSort(): bool
	{
		return true;
	}

	public function getTitle(): ?string
	{
		return Loc::getMessage('TAB_NAME_BIZPROC');
	}

	public function setContext($context): void
	{
		$this->context = $context;
	}

	public function getShortTitle(): ?string
	{
		return Loc::getMessage('TAB_SHORTNAME_BIZPROC');
	}

	public function getId(): string
	{
		return 'bizproc';
	}

	public function getIconId(): string
	{
		return 'business_process';
	}

	public static function onBeforeTabsGet(): array
	{
		return [
			[
				'code' => 'bizproc',
				'class' => static::class
			],
		];
	}
}
