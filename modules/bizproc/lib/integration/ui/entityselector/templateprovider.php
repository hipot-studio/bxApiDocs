<?php

namespace Bitrix\Bizproc\Integration\UI\EntitySelector;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Internal\Access\Permission\PermissionDictionary;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Bizproc\Workflow\Template\Entity\EO_WorkflowTemplate_Collection;
use Bitrix\Bizproc\Workflow\Template\Tpl;
use Bitrix\Bizproc\WorkflowTemplateTable;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\UI\EntitySelector\BaseProvider;
use Bitrix\UI\EntitySelector\Dialog;
use Bitrix\UI\EntitySelector\Item;
use Bitrix\UI\EntitySelector\SearchQuery;
use Bitrix\UI\EntitySelector\Tab;

class TemplateProvider extends BaseProvider
{
	protected const ENTITY_ID = 'bizproc-template';
	protected const TAB_ID = 'templates';
	protected const ITEM_MODULE_ID_PREFIX = 'module:';
	protected const ITEM_DOCUMENT_TYPE_PREFIX = 'document:';
	/** How many editable templates a search or a type of document shows in editableNodesOnly. */
	protected const EDITABLE_NODES_LIMIT = 100;
	/** How many templates editableNodesOnly reads per query, the authorship is warmed up for the whole page. */
	protected const EDITABLE_NODES_PAGE_SIZE = 100;
	/** How many templates a search or a type of document reads at most in editableNodesOnly, a check each. */
	protected const EDITABLE_NODES_SCAN_LIMIT = 1000;

	protected ?array $complexDocumentTypesCache = null;

	public function __construct(array $options = [])
	{
		parent::__construct();

		$this->options['showManual'] = (isset($options['showManual']) && $options['showManual'] === true);
		// templates of the new designer the current user may edit, whatever his right to start them
		$this->options['editableNodesOnly'] = ($options['editableNodesOnly'] ?? false) === true;
	}

	public function isAvailable(): bool
	{
		return $this->getCurrentUserId() > 0;
	}

	public function getItems(array $ids): array
	{
		$ids = array_filter(array_map('intval', $ids));
		$templates = $this->filterVisibleTemplates($this->getTemplatesByIds($ids, $this->getDefaultTemplateFilter()));
		$currentUserId = $this->getCurrentUserId();
		$isAdmin = $this->isUserWorkflowTemplateAdmin($currentUserId);

		$items = [];
		foreach ($templates as $template)
		{
			if ($this->canUserStartWorkflow($currentUserId, $template->getDocumentComplexType()))
			{
				$items[] = $this->makeTemplateItem($template, $isAdmin, false);
			}
		}

		return $items;
	}

	public function fillDialog(Dialog $dialog): void
	{
		$this->addTemplatesTab($dialog);
		$currentUserId = $this->getCurrentUserId();

		$complexDocumentTypes = $this->getComplexDocumentTypes();
		foreach ($complexDocumentTypes as $documentType)
		{
			$moduleId = $documentType[0];
			if (IsModuleInstalled($moduleId) && $this->canUserStartWorkflow($currentUserId, $documentType))
			{
				$moduleItem = $this->getModuleItem($dialog, $moduleId);
				if (!$dialog->getItemCollection()->has($moduleItem))
				{
					$moduleItem->setNodeOptions(['dynamic' => true, 'open' => false]);
					$dialog->addItem($moduleItem);
				}
			}
		}

		$this->openPreselectedItemTree($dialog);
	}

	protected function addTemplatesTab(Dialog $dialog): void
	{
		$dialog->addTab(new Tab([
			'id' => static::TAB_ID,
			'title' => Loc::getMessage('BIZPROC_ENTITY_SELECTOR_TEMPLATES_TAB_TEMPLATES_TITLE'),
			'itemOrder' => ['sort' => 'asc nulls last'],
			'stub' => true,
			'stubOptions' => [
				'title' => Loc::getMessage('BIZPROC_ENTITY_SELECTOR_TEMPLATES_TAB_STUB_TITLE'),
			],
			'icon' => [
				'default' => 'o-refresh',
				'selected' => 'o-refresh',
			],
		]));
	}

	protected function openPreselectedItemTree(Dialog $dialog): void
	{
		$currentUserId = $this->getCurrentUserId();

		$preselectedItems = $dialog->getPreselectedCollection()->getEntityItems(static::ENTITY_ID);
		$ids = array_keys($preselectedItems);
		$templates = $this->filterVisibleTemplates(
			$this->getTemplatesByIds(array_filter(array_map('intval', $ids)), $this->getListingTemplateFilter())
		);

		foreach ($templates as $template)
		{
			if (
				IsModuleInstalled($template->getModuleId())
				&& $this->canUserStartWorkflow($currentUserId, $template->getDocumentComplexType())
			)
			{
				$this->openTemplateTree($dialog, $template);
			}
		}
	}

	protected function openTemplateTree(Dialog $dialog, Tpl $template): void
	{
		$currentUserId = $this->getCurrentUserId();

		$moduleItem = $dialog->getItemCollection()->get(
			static::ENTITY_ID,
			$this->createModuleId($template->getModuleId())
		);
		if ($moduleItem)
		{
			$moduleItem
				->setNodeOptions(['open' => true, 'dynamic' => false, 'itemOrder' => ['sort' => 'asc nulls last']])
				->setSort(1)
			;

			$documentItem = $moduleItem->getChildren()->get(
				static::ENTITY_ID,
				$this->createDocumentId($template->getModuleId(), $template->getDocumentType())
			);
			if (!$documentItem)
			{
				$this->fillModuleItem($dialog, $moduleItem, $currentUserId);
				$documentItem = $moduleItem->getChildren()->get(
					static::ENTITY_ID,
					$this->createDocumentId($template->getModuleId(), $template->getDocumentType())
				);
			}
			$documentItem
				->setNodeOptions(['open' => true, 'dynamic' => false, 'itemOrder' => ['sort' => 'asc nulls last']]) // dynamic => true
				->setSort(1)
			;

			$templateItem = $documentItem->getChildren()->get(static::ENTITY_ID, $template->getId());
			if (!$templateItem)
			{
				$this->fillDocumentItem($dialog, $documentItem, $currentUserId);
				$templateItem = $documentItem->getChildren()->get(static::ENTITY_ID, $template->getId());
			}
			$templateItem?->setSort(1);
		}
	}

	protected function getModuleItem(Dialog $dialog, string $moduleId): Item
	{
		$id = $this->createModuleId($moduleId);
		$moduleItem = $dialog->getItemCollection()->get(static::ENTITY_ID, $id);
		if ($moduleItem === null)
		{
			$title = \CBPHelper::getModuleName($moduleId) ?: $moduleId;
			$moduleItem = $this->makeItem(['id' => $id, 'title' => $title]);
			$moduleItem->setCustomData(['moduleId' => $moduleId]);
			$moduleItem->setSearchable(false);
		}

		return $moduleItem;
	}

	protected function getDocumentItem(Dialog $dialog, array $complexDocumentType): Item
	{
		$id = $this->createDocumentId($complexDocumentType[0], $complexDocumentType[2]);
		$documentItem = $dialog->getItemCollection()->get(static::ENTITY_ID, $id);
		if ($documentItem === null)
		{
			$documentService = \CBPRuntime::getRuntime()->getDocumentService();

			$title = $documentService->getDocumentTypeCaption($complexDocumentType);
			if (\CBPHelper::isEmptyValue($title))
			{
				$title = $complexDocumentType[2];
			}

			$documentItem = $this->makeItem(['id' => $id, 'title' => $title]);
			$documentItem->setCustomData([
				'moduleId' => $complexDocumentType[0],
				'documentType' => $complexDocumentType[2],
			]);
			$documentItem->setSearchable(false);
		}

		return $documentItem;
	}

	public function getChildren(Item $parentItem, Dialog $dialog): void
	{
		$currentUserId = $this->getCurrentUserId();
		$parentItemId = $parentItem->getId();

		if (mb_strpos($parentItemId, static::ITEM_MODULE_ID_PREFIX) === 0)
		{
			if (mb_strpos($parentItemId, static::ITEM_DOCUMENT_TYPE_PREFIX) !== false)
			{
				$this->fillDocumentItem($dialog, $parentItem, $currentUserId);
			}
			else
			{
				$this->fillModuleItem($dialog, $parentItem, $currentUserId);
			}

			$dialog->addItems($parentItem->getChildren()->getAll());
		}

		parent::getChildren($parentItem, $dialog);
	}

	protected function fillModuleItem(Dialog $dialog, Item $moduleItem, int $currentUserId): void
	{
		$moduleId = $this->parseModuleItemId($moduleItem->getId());
		if ($moduleId && IsModuleInstalled($moduleId))
		{
			$complexDocumentTypes = $this->getComplexDocumentTypes($moduleId);
			foreach ($complexDocumentTypes as $complexDocumentType)
			{
				if ($this->canUserStartWorkflow($currentUserId, $complexDocumentType))
				{
					$documentItem = $this->getDocumentItem($dialog, $complexDocumentType);
					$documentItem->setNodeOptions(['dynamic' => true]);
					$moduleItem->addChild($documentItem);
				}
			}
		}
	}

	protected function fillDocumentItem(Dialog $dialog, Item $documentItem, int $currentUserId): void
	{
		[$moduleId, $documentType] = $this->parseDocumentItemId($documentItem->getId());

		if ($moduleId && $documentType && IsModuleInstalled($moduleId))
		{
			$templates = $this->getTemplatesByDocumentType($moduleId, $documentType);
			$isAdmin = $this->isUserWorkflowTemplateAdmin($currentUserId);
			foreach ($templates as $template)
			{
				if ($this->canUserStartWorkflow($currentUserId, $template->getDocumentComplexType()))
				{
					$item = $this->makeTemplateItem($template, $isAdmin);
					$documentItem->addChild($item);
				}
			}
		}
	}

	private function getTemplatesByIds(array $ids, ConditionTree $filter): EO_WorkflowTemplate_Collection
	{
		if (!$ids)
		{
			return new EO_WorkflowTemplate_Collection();
		}

		$query =
			WorkflowTemplateTable::query()
				->setSelect(['ID', 'MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE', 'NAME', 'TYPE'])
				->where($filter)
		;
		if (count($ids) === 1)
		{
			$query->where('ID', $ids[0]);
		}
		else
		{
			$query->whereIn('ID', $ids);
		}

		return $query->exec()->fetchCollection();
	}

	private function getTemplatesByDocumentType(
		string $moduleId,
		string $documentType
	): \Bitrix\Bizproc\Workflow\Template\Entity\EO_WorkflowTemplate_Collection
	{
		$query =
			WorkflowTemplateTable::query()
				->setSelect(['ID', 'MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE', 'NAME', 'TYPE'])
				->where('MODULE_ID', $moduleId)
				->where('DOCUMENT_TYPE', $documentType)
				->where($this->getListingTemplateFilter())
		;

		return $this->fetchVisibleTemplates($query);
	}

	protected function getComplexDocumentTypes(string $moduleId = ''): array
	{
		if ($this->complexDocumentTypesCache === null)
		{
			$query =
				WorkflowTemplateTable::query()
					->setDistinct()
					->setSelect(['MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE'])
					->where($this->getListingTemplateFilter())
			;
			$complexDocumentTypes = $query->exec()->fetchAll();

			$this->complexDocumentTypesCache = [];
			foreach ($complexDocumentTypes as $documentType)
			{
				$this->complexDocumentTypesCache[] =
					[$documentType['MODULE_ID'], $documentType['ENTITY'], $documentType['DOCUMENT_TYPE']]
				;
			}
		}

		$filter = static fn ($docType) => ($docType[0] === $moduleId);

		return $moduleId ? array_filter($this->complexDocumentTypesCache, $filter) : $this->complexDocumentTypesCache;
	}

	public function doSearch(SearchQuery $searchQuery, Dialog $dialog): void
	{
		$currentUserId = $this->getCurrentUserId();
		$isAdmin = $this->isUserWorkflowTemplateAdmin($currentUserId);

		$query =
			WorkflowTemplateTable::query()
				->setSelect(['ID', 'MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE', 'NAME', 'TYPE'])
				->where($this->getListingTemplateFilter())
		;

		$search = $searchQuery->getQuery();
		if ($isAdmin && is_numeric($search))
		{
			$query->whereLike(Query::expr()->concat('NAME', 'ID'), "%$search%");
		}
		else
		{
			$query->whereLike('NAME', "%$search%");
		}

		$templates = $this->fetchVisibleTemplates($query);

		$items = [];
		foreach ($templates as $template)
		{
			if ($this->canUserStartWorkflow($currentUserId, $template->getDocumentComplexType()))
			{
				$items[] = $this->makeTemplateItem($template, $isAdmin, false);
			}
		}

		if ($items)
		{
			$dialog->addItems($items);
		}
	}

	protected function getDefaultTemplateFilter(): ConditionTree
	{
		$filter = Query::filter();
		$filter->where('ACTIVE', 'Y');

		$autoExecuteFilter =
			Query::filter()
				->logic(ConditionTree::LOGIC_OR)
				->where('AUTO_EXECUTE', '<', \CBPDocumentEventType::Automation)
		;

		if ($this->options['showManual'])
		{
			$autoExecuteFilter->where('AUTO_EXECUTE', \CBPDocumentEventType::Manual);
		}

		if ($this->isEditableNodesOnly())
		{
			$filter->where('TYPE', WorkflowTemplateType::Nodes->value);
		}

		return $filter->where($autoExecuteFilter);
	}

	/**
	 * Templates the dialog offers; a selected template outside of them still shows as selected.
	 */
	protected function getListingTemplateFilter(): ConditionTree
	{
		return $this->getDefaultTemplateFilter();
	}

	protected function filterTemplates(EO_WorkflowTemplate_Collection $templates): EO_WorkflowTemplate_Collection
	{
		return $templates;
	}

	private function filterVisibleTemplates(EO_WorkflowTemplate_Collection $templates): EO_WorkflowTemplate_Collection
	{
		$templates = $this->filterTemplates($templates);
		if (!$this->isEditableNodesOnly())
		{
			return $templates;
		}

		$userId = $this->getCurrentUserId();
		$accessService = $this->getTemplateAccessService();
		// without the right to edit any template no template is editable: no check per template
		if (!$accessService->canEditTemplates($userId))
		{
			return new EO_WorkflowTemplate_Collection();
		}

		$this->removeNotEditableTemplates($templates, $accessService, $userId);

		return $templates;
	}

	/**
	 * Templates of a listing the user may see. The right to edit is checked per template, so in editableNodesOnly
	 * the newest templates are read page by page until enough editable ones are found or the budget of the rows
	 * read is spent: the limit bounds what is shown and what is checked, not the rows before the check, so the
	 * templates of others do not hide an older template the user edits.
	 */
	private function fetchVisibleTemplates(Query $query): EO_WorkflowTemplate_Collection
	{
		if (!$this->isEditableNodesOnly())
		{
			return $this->filterVisibleTemplates($query->exec()->fetchCollection());
		}

		$visibleTemplates = new EO_WorkflowTemplate_Collection();
		$userId = $this->getCurrentUserId();
		$accessService = $this->getTemplateAccessService();
		// without the right to edit any template no template is editable: no query and no check per template
		if (!$accessService->canEditTemplates($userId))
		{
			return $visibleTemplates;
		}

		$limit = $this->getEditableNodesLimit();
		$budget = $this->getEditableNodesScanLimit();
		$lastId = null;
		while ($budget > 0)
		{
			$pageSize = min($this->getEditableNodesPageSize(), $budget);
			// the query itself is never run: a clone takes the page condition, the built SQL is cached per query
			$pageQuery = (clone $query)->setOrder(['ID' => 'DESC'])->setLimit($pageSize);
			if ($lastId !== null)
			{
				$pageQuery->where('ID', '<', $lastId);
			}

			$templates = $pageQuery->exec()->fetchCollection();
			$readCount = $templates->count();
			if ($readCount === 0)
			{
				break;
			}

			$budget -= $readCount;
			$lastId = min(array_map('intval', $templates->getIdList()));

			$templates = $this->filterTemplates($templates);
			$this->warmupEditRight($templates, $accessService, $userId);
			foreach ($templates as $template)
			{
				if (!$accessService->canEdit((int)$template->getId(), $userId))
				{
					continue;
				}

				$visibleTemplates->add($template);
				if ($visibleTemplates->count() >= $limit)
				{
					return $visibleTemplates;
				}
			}

			if ($readCount < $pageSize)
			{
				break;
			}
		}

		return $visibleTemplates;
	}

	private function removeNotEditableTemplates(
		EO_WorkflowTemplate_Collection $templates,
		TemplateAccessService $accessService,
		int $userId,
	): void
	{
		$this->warmupEditRight($templates, $accessService, $userId);
		foreach ($templates->getAll() as $template)
		{
			$templateId = (int)$template->getId();
			if (!$accessService->canEdit($templateId, $userId))
			{
				$templates->removeByPrimary($templateId);
			}
		}
	}

	private function warmupEditRight(
		EO_WorkflowTemplate_Collection $templates,
		TemplateAccessService $accessService,
		int $userId,
	): void
	{
		$templateIds = array_map('intval', $templates->getIdList());
		if ($templateIds)
		{
			$accessService->warmupAuthorshipForPermission(
				$templateIds,
				PermissionDictionary::BIZPROC_TEMPLATE_EDIT,
				$userId,
			);
		}
	}

	protected function getEditableNodesLimit(): int
	{
		return static::EDITABLE_NODES_LIMIT;
	}

	protected function getEditableNodesPageSize(): int
	{
		return static::EDITABLE_NODES_PAGE_SIZE;
	}

	protected function getEditableNodesScanLimit(): int
	{
		return static::EDITABLE_NODES_SCAN_LIMIT;
	}

	protected function isEditableNodesOnly(): bool
	{
		return ($this->options['editableNodesOnly'] ?? false) === true;
	}

	protected function getTemplateAccessService(): TemplateAccessService
	{
		return new TemplateAccessService();
	}

	protected function canUserStartWorkflow(int $userId, array $complexDocumentType): bool
	{
		if ($this->isEditableNodesOnly())
		{
			return true;
		}

		if ($this->isUserWorkflowTemplateAdmin($userId))
		{
			return true;
		}

		try
		{
			return \CBPDocument::canUserOperateDocumentType(
				\CBPCanUserOperateOperation::StartWorkflow,
				$userId,
				$complexDocumentType
			);
		}
		catch (\CBPArgumentNullException $exception)
		{
			//return false;
		}

		return false;
	}

	private function makeItem(array $data, bool $addTab = true): Item
	{
		$item = new Item([
			'id' => $data['id'],
			'entityId' => static::ENTITY_ID,
			'title' => $data['title'],
		]);
		if ($addTab)
		{
			$item->addTab(static::TAB_ID);
		}

		return $item;
	}

	private function makeTemplateItem(Tpl $template, bool $isAdmin, bool $addTab = true): Item
	{
		$postfix = $isAdmin ? $this->makeTitlePostfix($template->getId()) : '';

		return $this->makeItem(
			['id' => $template->getId(), 'title' => $template->getName() . $postfix],
			$addTab
		);
	}

	protected function isUserWorkflowTemplateAdmin(int $userId): bool
	{
		return (new \CBPWorkflowTemplateUser($userId))->isAdmin();
	}

	protected function getCurrentUserId(): int
	{
		return (int)(CurrentUser::get()->getId());
	}

	protected function createModuleId(string $moduleId): string
	{
		return static::ITEM_MODULE_ID_PREFIX . $moduleId;
	}

	protected function createDocumentId(string $moduleId, string $documentId): string
	{
		return $this->createModuleId($moduleId) . '@' . static::ITEM_DOCUMENT_TYPE_PREFIX . $documentId;
	}

	protected function parseModuleItemId(string $id): string
	{
		return mb_substr($id, strlen(static::ITEM_MODULE_ID_PREFIX));
	}

	protected function parseDocumentItemId(string $id): array
	{
		[$moduleItemId, $documentItemId] = mb_split('@', $id);

		$document = mb_substr($documentItemId, strlen(static::ITEM_DOCUMENT_TYPE_PREFIX));

		return [$this->parseModuleItemId($moduleItemId), $document];
	}

	protected function makeTitlePostfix(string | int $id): string
	{
		return sprintf(' [%s]', $id);
	}
}
