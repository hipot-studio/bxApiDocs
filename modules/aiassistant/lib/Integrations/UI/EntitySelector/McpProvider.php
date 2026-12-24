<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Integrations\UI\EntitySelector;

use Bitrix\AiAssistant\Facade\User;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpLockDto;
use Bitrix\AiAssistant\RemoteMcp\Grid\Provider\McpSelectorProvider;
use Bitrix\AiAssistant\RemoteMcp\Grid\Provider\Params\McpServer\McpServerFilter;
use Bitrix\AiAssistant\RemoteMcp\Grid\Provider\Params\McpServer\McpServerParams;
use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\AiAssistant\RemoteMcp\Service\PermissionService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\UI\EntitySelector\BaseProvider;
use Bitrix\UI\EntitySelector\Dialog;
use Bitrix\UI\EntitySelector\Item;

class McpProvider extends BaseProvider
{
	protected const ENTITY_ID = 'mcp-server';
	protected const ENTITY_AUTH_ID = 'mcp-server-auth';
	protected const ENTITY_FAKE_ID = 'mcp-fake';
	protected const ENTITY_MARKETPLACE_ID = 'mcp-marketplace';

	public function __construct(array $options = [])
	{
		parent::__construct();

		if (isset($options['agentMode']) && is_bool($options['agentMode']))
		{
			$this->options['agentMode'] = $options['agentMode'];
		}

		if (isset($options['mcpServerId']) && is_int($options['mcpServerId']))
		{
			$this->options['mcpServerIds'] = [$options['mcpServerId']];
		}
	}

	public function isAvailable(): bool
	{
		$user = User::getInstance();

		return $user !== null && $user->isAuthorized();
	}

	public function fillDialog(Dialog $dialog): void
	{
		$feature = RemoteMcpFeature::getInstance();

		// The regional check covers the branch of external servers only.
		if ($feature->isFeatureOn() && !$feature->isFeatureMissingInRegion())
		{
			$this->fillRemoteMcp($dialog);
			if (!$feature->isLocked())
			{
				$canManage = $this->canCurrentUserManage();
				$dialog->getCustomData()->set('enableFooter', $canManage);
				$dialog->getCustomData()->set('canManage', $canManage);
			}
		}

		$this->fillLocalMcp($dialog);
	}

	private function fillRemoteMcp(Dialog $dialog): void
	{
		$sort = 1;
		$items = $this->getMcpServers();
		foreach ($items as $item)
		{
			$item->setSort($sort++);
			$dialog->addItem($item);
		}

		$preselectedItem = $dialog->getPreselectedCollection()->getAll()[0] ?? null;
		if ($preselectedItem !== null && $preselectedItem->getItem() !== null)
		{
			$mcpServerId = $preselectedItem->getItem()->getCustomData()->get('mcp')['id'] ?? null;
			$mcpServerItem = $dialog->getItemCollection()->get(static::ENTITY_ID, $mcpServerId);
			if ($mcpServerItem !== null && $mcpServerItem->getChildren()->count() > 0)
			{
				$mcpServerItem->setNodeOptions(['open' => true]);
			}
		}

		if ($dialog->getItemCollection()->count() === 1)
		{
			$firstItem = $dialog->getItemCollection()->getAll()[0];
			if ($firstItem->getChildren()->count() > 0)
			{
				$firstItem->setNodeOptions(['open' => true]);
			}
		}

		if ($this->getOption('mcpServerIds') === null)
		{
			$this->addMarketplaceItem($dialog);
		}
	}

	private function fillLocalMcp(Dialog $dialog): void
	{
		// Local MCP servers are not supported
	}

	private function addMarketplaceItem(Dialog $dialog): void
	{
		$dialog->addItem(new Item([
			'id' => 'marketplace',
			'entityId' => static::ENTITY_MARKETPLACE_ID,
			'title' => Loc::getMessage('AIASSISTANT_MCP_SELECTOR_MARKETPLACE'),
			'tabs' => 'recents',
			'avatarOptions' => [
				'icon' => \Bitrix\UI\Public\Enum\IconSet\Solid::MARKET,
				'bgColor' => 'var(--ui-color-accent-soft-grey-1)',
				'iconColor' => '#A8ADB4',
			],
			'customData' => [
				'link' => '/market/category/mcp/',
			],
		]));
	}

	public function getItems(array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}

		return $this->getMcpServers(['authIds' => $ids]);
	}

	public function getMcpServers(array $options = []): array
	{
		$dialogOptions = $this->getOptions();
		$options = array_merge($dialogOptions, $options);

		$itemCollection = static::getMcpServerCollection($options);
		// The lock belongs to the portal, not to the item: resolved once for the whole list.
		$lock = RemoteMcpFeature::getInstance()->resolveLock();
		$items = [];
		foreach ($itemCollection as $item)
		{
			$items[] = static::makeItem($item, $lock);
		}

		return $items;
	}

	public static function getMcpServerCollection(array $options = []): array
	{
		$pager = new PageNavigation('nav-selector');
		$pager->setPageSize(100);

		$filter = new McpServerFilter();

		$currentUserId = (
			!empty($options['currentUserId']) && is_int($options['currentUserId'])
				? $options['currentUserId']
				: User::getCurrentUserId()
		);

		if (isset($options['agentMode']) && is_bool($options['agentMode']))
		{
			$filter->setAgentMode($options['agentMode']);
		}

		if (!empty($options['mcpServerIds']) && is_array($options['mcpServerIds']))
		{
			$filter->setIds($options['mcpServerIds']);
		}

		if (!empty($options['authIds']) && is_array($options['authIds']))
		{
			$filter->setAuthIds($options['authIds']);
		}

		$params = new McpServerParams(pager: $pager, filter: $filter);

		return ServiceLocator::getInstance()->get(McpSelectorProvider::class)->getList($params, $currentUserId);
	}

	public static function makeItem(array $mcpServer, ?McpLockDto $lock = null): Item
	{
		$authorizations = !empty($mcpServer['authorizations']) ? $mcpServer['authorizations'] : [];
		$authorizationCount = count($authorizations);
		$hasOneAuth = $authorizationCount === 1;

		$item = new Item([
			'id' => $hasOneAuth ? $authorizations[0]['id'] : $mcpServer['id'],
			'entityId' => $hasOneAuth ? static::ENTITY_AUTH_ID : static::ENTITY_ID,
			'title' => $mcpServer['name'],
			'avatar' => $mcpServer['iconUrl'],
			'tabs' => 'recents',
		]);

		$mcpCustomData = [...$mcpServer];
		unset($mcpCustomData['authorizations']);
		$item->getCustomData()->set('mcp', $mcpCustomData);

		if (!$mcpServer['isActive'])
		{
			$lock ??= RemoteMcpFeature::getInstance()->resolveLock();

			$item->setLocked();
			// The reason travels together with the way out of it: the client opens the slider by
			// the code or by the feature promoter id and computes neither of them itself.
			$item->getCustomData()->set('lockReason', $lock?->reason->value ?? '');
			$item->getCustomData()->set('sliderCode', $lock?->sliderCode);
			$item->getCustomData()->set('sliderFeatureId', $lock?->sliderFeatureId);
		}
		else if ($authorizationCount === 0)
		{
			$item->getCustomData()->set('connected', false);
		}
		elseif ($authorizationCount === 1)
		{
			$item->setSupertitle($authorizations[0]['name']);
			$item->getCustomData()->set('auth', $authorizations[0]);
			$item->getCustomData()->set('connected', true);
		}
		else
		{
			$item->setEntityType('group');
			$item->getCustomData()->set('connected', true);
			foreach ($authorizations as $authorization)
			{
				$authItem = new Item([
					'id' => $authorization['id'],
					'entityId' => static::ENTITY_AUTH_ID,
					'title' => $authorization['name'],
					'avatar' => empty($mcpServer['iconUrl']) ? null : $mcpServer['iconUrl'],
					'customData' => [
						'auth' => $authorization,
						'mcp' => $mcpCustomData,
					],
				]);

				$item->addChild($authItem);
			}
		}

		return $item;
	}

	private function canCurrentUserManage(): bool
	{
		$user = User::getInstance();

		$currentUserId = (int)($user?->getId() ?? 0);
		if ($currentUserId <= 0)
		{
			return false;
		}

		$isAdmin = false;
		if (Loader::includeModule('bitrix24'))
		{
			$isAdmin = \CBitrix24::isPortalAdmin($currentUserId);
		}
		else
		{
			$isAdmin = $user?->isAdmin() ?? false;
		}

		$permissionService = ServiceLocator::getInstance()
			->get(PermissionService::class);

		return $permissionService->canManage($currentUserId, $isAdmin);
	}
}
