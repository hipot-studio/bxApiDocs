<?php

namespace Bitrix\Tasks\Integration\UI\EntitySelector;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\Loc;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\TemplateAccessController;
use Bitrix\Tasks\Slider\Path\PathMaker;
use Bitrix\Tasks\Slider\Path\TemplatePathMaker;
use Bitrix\Tasks\V2\Internal\Access\Service\TemplateRightService;
use Bitrix\Tasks\V2\Internal\Access\Task\ActionDictionary as TaskActionDictionary;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Public\Provider\Template\TemplateRecentProvider;
use Bitrix\UI\EntitySelector\BaseProvider;
use Bitrix\UI\EntitySelector\Dialog;
use Bitrix\UI\EntitySelector\Item;
use Bitrix\UI\EntitySelector\PreselectedItem;
use Bitrix\UI\EntitySelector\RecentItem;
use Bitrix\UI\EntitySelector\SearchQuery;
use Bitrix\UI\EntitySelector\Tab;
use CTaskTemplates;

class TaskTemplateProvider extends BaseProvider
{
	protected const ENTITY_ID = 'task-template';
	protected const LIMIT = 30;
	private const MOBILE_CONTEXT = 'mobile-task';

	protected int $templateId;
	protected bool $withFooter = true;
	protected bool $withTab = false;
	protected bool $checkListCopyTarget = false;
	protected TemplateRecentProvider $templateRecentProvider;

	/** @var array<int, array> Copy target rights keyed by template id. */
	private array $checkListCopyRights = [];

	public function __construct(array $options = [])
	{
		parent::__construct();

		$this->templateId = $options['templateId'] ?? 0;
		$this->withFooter = $options['withFooter'] ?? true;
		$this->withTab = $options['withTab'] ?? false;
		$this->checkListCopyTarget = !empty($options['checkListCopyTarget']);
		$this->templateRecentProvider = Container::getInstance()->get(TemplateRecentProvider::class);
	}

	public function isAvailable(): bool
	{
		return $GLOBALS['USER']->isAuthorized();
	}

	public function getItems(array $ids): array
	{
		return $this->getTemplateItems(['ids' => $ids]);
	}

	public function getSelectedItems(array $ids): array
	{
		$items = $this->getTemplateItems(['ids' => $ids]);

		if ($this->checkListCopyTarget)
		{
			$this->markCheckListCopyTargetItems($items);
		}

		return $items;
	}

	public function doSearch(SearchQuery $searchQuery, Dialog $dialog): void
	{
		$dialog->addItems(
			$this->getTemplateItems(['searchQuery' => $searchQuery->getQuery()])
		);

		$this->markCheckListCopyTargets($dialog);
	}

	public function fillDialog(Dialog $dialog): void
	{
		if ($this->isMobileContext($dialog))
		{
			$this->fillMobileDialog($dialog);
		}
		else
		{
			$this->fillWebDialog($dialog);
		}

		if ($this->withFooter)
		{
			$dialog->setFooter('BX.Tasks.EntitySelector.Footer', $this->getFooterOptions($dialog->getContext()));
		}

		$this->addTab($dialog);
		$this->markCheckListCopyTargets($dialog, withPreselected: true);
	}

	protected function addTab(Dialog $dialog): void
	{
		if (!$this->withTab)
		{
			return;
		}

		$tab = new Tab([
			'id' => static::ENTITY_ID,
			'title' => Loc::getMessage('TASKS_UI_ENTITY_SELECTOR_TASK_TEMPLATE_PROVIDER_TEMPLATES'),
			'stub' => true,
			'icon' => [
				'default' => 'template-task',
			],
		]);

		$dialog->addTab($tab);
	}

	private function fillMobileDialog(Dialog $dialog): void
	{
		$recentItemIds = $this->getRecentItemsIds($dialog);
		$remainingSlots = static::LIMIT - count($recentItemIds);
		if ($remainingSlots > 0)
		{
			$templateItems = $this->getTemplateItems([
				'excludeIds' => $recentItemIds,
				'limit' => $remainingSlots,
			]);

			$dialog->addRecentItems($templateItems);
		}
	}

	private function fillWebDialog(Dialog $dialog): void
	{
		$this->fillWithBusinessRecentItems($dialog);

		$remainingSlots = static::LIMIT - $dialog->getItemCollection()->count();
		if ($remainingSlots > 0)
		{
			$templateItems = $this->getTemplateItems([
				'excludeIds' => $this->getRecentItemsIds($dialog),
				'limit' => $remainingSlots,
			]);

			$dialog->addItems($templateItems);
		}
	}

	private function getFooterOptions(string $context): array
	{
		$userId = (int)CurrentUser::get()->getId();
		$templateAddUrl = (new TemplatePathMaker(0, PathMaker::EDIT_ACTION, $userId))
			->addQueryParam('context', $context)
			->makeEntityPath();

		return [
			'templateAddUrl' => $templateAddUrl,
			'canCreateTemplate' => TemplateAccessController::can($userId, ActionDictionary::ACTION_TEMPLATE_CREATE),
			'context' => $context,
		];
	}

	private function fillWithBusinessRecentItems(Dialog $dialog): void
	{
		$dialog->cleanRecentItems();

		$templateIds = $this->templateRecentProvider->getRecentIds($GLOBALS['USER']->getId());
		$templates = $this->getTemplates(['ids' => $templateIds]);

		$templateIds = array_fill_keys($templateIds, null);
		$templates = array_filter(array_replace($templateIds, $templates));

		foreach ($templates as $id => $title)
		{
			if ($title === null)
			{
				continue;
			}

			if ($dialog->getItemCollection()->count() >= static::LIMIT)
			{
				break;
			}

			$dialog->addRecentItem(static::makeItem($id, $title));
		}
	}

	private function isMobileContext(Dialog $dialog): bool
	{
		return $dialog->getContext() === self::MOBILE_CONTEXT;
	}

	private function getRecentItemsIds(Dialog $dialog): array
	{
		$recentItems = $dialog->getRecentItems()->getAll();

		return array_map(
			static function (RecentItem $item) {
				return $item->getId();
			},
			$recentItems
		);
	}

	private function getTemplateItems(array $options = []): array
	{
		return $this->makeTemplateItems($this->getTemplates($options));
	}

	private function getTemplates(array $options = []): array
	{
		$options = array_merge($this->getOptions(), $options);
		$templates = [];

		$order = ['ID' => 'desc'];
		$filter = $this->getFilterByOptions($options);
		$parameters = [
			'USER_ID' => $GLOBALS['USER']->getId(),
		];

		$navigation = [
			'NAV_PARAMS' => [
				'nTopCount' => $options['limit'] ?? static::LIMIT,
			],
		];
		$select = ['ID', 'TITLE'];

		$templatesResult = CTaskTemplates::GetList($order, $filter, $navigation, $parameters, $select);
		while ($template = $templatesResult->Fetch())
		{
			$templates[$template['ID']] = $template['TITLE'];
		}

		return $templates;
	}

	protected function getFilterByOptions(array $options): array
	{
		$filter = [];

		if (
			array_key_exists('searchQuery', $options)
			&& $options['searchQuery'] !== ''
		)
		{
			$filter['%TITLE'] = $options['searchQuery'];
		}

		if (
			array_key_exists('ids', $options)
			&& is_array($options['ids'])
			&& !empty($options['ids'])
		)
		{
			$filter['ID'] = $options['ids'];
		}

		if (
			array_key_exists('excludeIds', $options)
			&& is_array($options['excludeIds'])
			&& !empty($options['excludeIds'])
		)
		{
			$filter['!ID'] = $options['excludeIds'];
		}

		$filter['!ID'][] = $this->templateId;

		return $filter;
	}

	private function makeTemplateItems(array $templates): array
	{
		return self::makeItems($templates);
	}

	private static function makeItems(array $templates): array
	{
		$result = [];
		foreach ($templates as $id => $title)
		{
			if (!empty($title))
			{
				$result[] = static::makeItem($id, $title);
			}
		}

		return $result;
	}

	protected static function makeItem(int $id, string $title): Item
	{
		return new Item([
			'entityId' => static::ENTITY_ID,
			'id' => $id,
			'title' => $title,
			'tabs' => ['recents', static::ENTITY_ID],
		]);
	}

	private function isCheckListCopyTarget(Dialog $dialog): bool
	{
		if ($this->checkListCopyTarget)
		{
			return true;
		}

		$entity = $dialog->getEntity(static::ENTITY_ID);

		return $entity !== null && !empty($entity->getOptions()['checkListCopyTarget']);
	}

	/**
	 * @param bool $withPreselected Resolve the preselected items of the dialog along with the listed ones.
	 */
	private function markCheckListCopyTargets(Dialog $dialog, bool $withPreselected = false): void
	{
		if (!$this->isCheckListCopyTarget($dialog))
		{
			return;
		}

		$items = $dialog->getItemCollection()->getEntityItems(static::ENTITY_ID);
		$templateIds = self::collectItemIds($items);

		if ($withPreselected)
		{
			// The dialog loads its preselected items after fillDialog() and marks them through
			// getSelectedItems(), where the dialog is out of reach. Resolving them here, together with
			// the listed ones, keeps the dialog at one rights batch.
			$templateIds = array_merge($templateIds, $this->getPreselectedTemplateIds($dialog));
		}

		$this->resolveCheckListCopyRights($templateIds);

		$this->markCheckListCopyTargetItems($items);
	}

	/**
	 * @param Item[] $items
	 */
	private function markCheckListCopyTargetItems(array $items): void
	{
		if (empty($items))
		{
			return;
		}

		$rights = $this->resolveCheckListCopyRights(self::collectItemIds($items));

		foreach ($items as $item)
		{
			$available = (bool)($rights[(int)$item->getId()]['edit'] ?? false);

			$item->setCustomData(['checkListCopyAvailable' => $available]);

			if (!$available)
			{
				$item->setLocked(true);
			}
		}
	}

	/**
	 * Asks the rights service about the templates no earlier pass has resolved yet and remembers the
	 * answer, so that the listed and the preselected items of one dialog cost a single batch.
	 *
	 * @param int[] $templateIds
	 * @return array<int, array> Rights keyed by template id.
	 */
	private function resolveCheckListCopyRights(array $templateIds): array
	{
		$unknownIds = array_values(array_unique(array_diff($templateIds, array_keys($this->checkListCopyRights))));
		if (empty($unknownIds))
		{
			return $this->checkListCopyRights;
		}

		$rights = Container::getInstance()->get(TemplateRightService::class)->getTemplateRightsBatch(
			(int)CurrentUser::get()->getId(),
			$unknownIds,
			['edit' => TaskActionDictionary::TEMPLATE_ACTIONS['edit']],
		);

		// A template the service said nothing about is remembered as an empty set of rights: the
		// marking reads that as a denial anyway, and a later pass over it then asks nothing.
		$this->checkListCopyRights += array_fill_keys($unknownIds, []);
		foreach ($rights as $templateId => $templateRights)
		{
			$this->checkListCopyRights[(int)$templateId] = $templateRights;
		}

		return $this->checkListCopyRights;
	}

	/**
	 * @param Item[] $items
	 * @return int[]
	 */
	private static function collectItemIds(array $items): array
	{
		return array_map(static fn (Item $item): int => (int)$item->getId(), $items);
	}

	/**
	 * @return int[]
	 */
	private function getPreselectedTemplateIds(Dialog $dialog): array
	{
		$ids = array_map(
			static fn (PreselectedItem $item): int => (int)$item->getId(),
			$dialog->getPreselectedCollection()->getEntityItems(static::ENTITY_ID),
		);

		return array_values(array_filter($ids, static fn (int $id): bool => $id > 0));
	}

	public static function getTemplateUrl(): string
	{
		$userId = (int)CurrentUser::get()->getId();

		return (new TemplatePathMaker(0, PathMaker::DEFAULT_ACTION, $userId))->makePathForEntitySelector();
	}

	public static function getTemplateLinkTitle(): string
	{
		return Loc::getMessage('TASKS_UI_ENTITY_SELECTOR_TASK_TEMPLATE_PROVIDER_ITEM_LINK_TITLE');
	}
}
