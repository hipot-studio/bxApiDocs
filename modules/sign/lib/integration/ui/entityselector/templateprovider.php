<?php

namespace Bitrix\Sign\Integration\Ui\EntitySelector;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Sign\Access\AccessController;
use Bitrix\Sign\Access\Permission\SignPermissionDictionary;
use Bitrix\Sign\Config\Storage;
use Bitrix\Sign\Item\Document\TemplateCollection;
use Bitrix\Sign\Item\Document\TemplateFolder;
use Bitrix\Sign\Item\DocumentTemplateGrid\Row;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\HandOut\HandOutTemplateService;
use Bitrix\Sign\Type\Template\EntityType;
use Bitrix\UI\EntitySelector;
use Bitrix\UI\EntitySelector\Dialog;

/**
 * Source of the "Documents" field of the hand-out: the templates a copy can be handed out from and the
 * sets - the folders - they are grouped into.
 *
 * A template the current user may not read never reaches the dialog, instead of reaching it locked
 * (ERR-007): the composition of the field is what the run of the operation is checked against, so a
 * template shown here and refused there would only teach the user which templates exist. An unfinished
 * template is left out for the same reason - there is nothing to build a copy from (ERR-006).
 *
 * Folders and templates share one entity, so their identifiers share one space: a folder is addressed
 * by its identifier behind a prefix, the way the composite identifiers of CRM entities are built. The
 * run of the operation takes templates alone, so a folder carries the templates it stands for in its
 * custom data - that is also what the number on its chip is counted from.
 */
class TemplateProvider extends EntitySelector\BaseProvider
{
	public const ENTITY_ID = 'sign-template';
	public const FOLDER_ID_PREFIX = 'folder-';

	private const TAB_ID = 'sign-template';

	/** Both lists are cut on their own, so the dialog shows at most twice this many entries. */
	private const DEFAULT_LIMIT = 50;

	/**
	 * Templates read for the whole page of sets at once. A set of a hand-out holds documents of one
	 * event of the personnel - a few of them - so the ceiling covers a page of fifty sets with a large
	 * margin. What does not fit under it is left out of the dialog whole rather than shown in part: the
	 * chip of a set carries the templates the run is given, so a cut composition would hand out a cut
	 * kit without saying so.
	 */
	private const FOLDER_TEMPLATES_LIMIT = 500;

	private const SEARCH_QUERY_MAX_LENGTH = 100;

	private readonly int $currentUserId;

	/**
	 * One controller per kind of entity for the whole request. A controller keeps the verdicts it has
	 * given, and the dialog asks about the templates two or three times over one request - through the
	 * list, through the composition of the sets and through the items it is asked to restore.
	 *
	 * The two are apart on purpose: the verdicts are kept by the numeric identifier alone, so a folder
	 * and a template of the same identifier would be answered for one another.
	 */
	private ?AccessController $templateAccessController = null;
	private ?AccessController $folderAccessController = null;

	public function __construct(array $options = [])
	{
		parent::__construct();

		$this->currentUserId = (int)CurrentUser::get()->getId();
		if ($this->currentUserId < 1)
		{
			throw new \Bitrix\Main\SystemException('Current user is not authorized');
		}
	}

	public function isAvailable(): bool
	{
		return Storage::instance()->isB2eAvailable();
	}

	/**
	 * @param array $ids
	 *
	 * @return EntitySelector\Item[]
	 */
	public function getItems(array $ids): array
	{
		$templateIds = [];
		$folderIds = [];
		foreach ($ids as $id)
		{
			$folderId = self::extractFolderId((string)$id);
			if ($folderId !== null)
			{
				$folderIds[] = $folderId;

				continue;
			}

			$templateId = (int)$id;
			if ($templateId > 0)
			{
				$templateIds[] = $templateId;
			}
		}

		$templates = $templateIds === []
			? new TemplateCollection()
			: Container::instance()->getDocumentTemplateRepository()->getByIds($templateIds)
		;

		return array_merge(
			$this->makeTemplateItems($this->filterAccessibleTemplates($this->filterIssuable($templates))),
			$this->makeFolderItems($this->loadAccessibleFoldersByIds($folderIds)),
		);
	}

	public function fillDialog(Dialog $dialog): void
	{
		$dialog->addTab(
			new EntitySelector\Tab([
				'id' => self::TAB_ID,
				'title' => Loc::getMessage('SIGN_INTEGRATION_UI_ENTITYSELECTOR_TEMPLATEPROVIDER_TAB'),
				'icon' => [
					'default' => 'o-file-text',
				],
			]),
		);

		$dialog->addRecentItems($this->collectItems(null));
	}

	public function doSearch(EntitySelector\SearchQuery $searchQuery, Dialog $dialog): void
	{
		$query = trim($searchQuery->getQuery());
		if ($query === '')
		{
			return;
		}

		$dialog->addItems($this->collectItems($query));
	}

	/**
	 * The identifier a folder is addressed by inside this source.
	 */
	public static function makeFolderId(int $folderId): string
	{
		return self::FOLDER_ID_PREFIX . $folderId;
	}

	/**
	 * @return int|null null when the identifier is that of a template and not of a folder
	 */
	public static function extractFolderId(string $id): ?int
	{
		if (!str_starts_with($id, self::FOLDER_ID_PREFIX))
		{
			return null;
		}

		$folderId = (int)substr($id, strlen(self::FOLDER_ID_PREFIX));

		return $folderId > 0 ? $folderId : null;
	}

	/**
	 * @return EntitySelector\Item[]
	 */
	private function collectItems(?string $searchQuery): array
	{
		$folders = $this->loadAccessibleFolders($searchQuery);

		return array_merge(
			$this->makeFolderItems($folders),
			$this->makeTemplateItems($this->loadIssuableTemplates($searchQuery)),
		);
	}

	/**
	 * Templates of the whole section and not of its top level alone: a template inside a set is handed
	 * out on its own just as well, and the search must find it by its name wherever it lies.
	 */
	private function loadIssuableTemplates(?string $searchQuery): TemplateCollection
	{
		$filter = $this->handOutTemplateService()->buildIssuableCondition();
		if ($searchQuery !== null)
		{
			$filter->whereLike('TITLE', $this->makeSearchPattern($searchQuery));
		}

		$templates = Container::instance()->getDocumentTemplateRepository()->getB2eEmployeeTemplateList(
			$this->applyTemplatePermissionFilter($filter),
			self::DEFAULT_LIMIT,
		);

		return $this->filterAccessibleTemplates($this->filterIssuable($templates));
	}

	/**
	 * @return array<int, TemplateFolder>
	 */
	private function loadAccessibleFolders(?string $searchQuery): array
	{
		$filter = Query::filter();
		if ($searchQuery !== null)
		{
			$filter->whereLike('FOLDER.TITLE', $this->makeSearchPattern($searchQuery));
		}

		$rows = Container::instance()->getTemplateGridRepository()->listByDepthAndEntityType(
			0,
			EntityType::FOLDER,
			$this->applyTemplatePermissionFilter($filter),
			self::DEFAULT_LIMIT,
		);

		$folderIds = array_map(static fn(Row $row): int => $row->id, $rows->toArray());

		return $this->loadAccessibleFoldersByIds($folderIds);
	}

	/**
	 * @param list<int> $folderIds
	 *
	 * @return array<int, TemplateFolder>
	 */
	private function loadAccessibleFoldersByIds(array $folderIds): array
	{
		$folderIds = array_values(array_filter($folderIds, static fn(int $id): bool => $id > 0));
		if ($folderIds === [])
		{
			return [];
		}

		$accessController = $this->folderAccessController ??= new AccessController($this->currentUserId);
		$accessService = Container::instance()->getTemplateAccessService();

		$folders = [];
		foreach (Container::instance()->getTemplateFolderRepository()->getByIds($folderIds) as $folder)
		{
			if ($folder->id !== null && $accessService->hasAccessToRead($folder, $accessController))
			{
				$folders[$folder->id] = $folder;
			}
		}

		return $folders;
	}

	/**
	 * @param array<int, TemplateFolder> $folders
	 *
	 * @return EntitySelector\Item[]
	 */
	private function makeFolderItems(array $folders): array
	{
		if ($folders === [])
		{
			return [];
		}

		$templateIdsByFolder = $this->loadFolderCompositions(array_keys($folders));

		$items = [];
		foreach ($folders as $folderId => $folder)
		{
			$templateIds = $templateIdsByFolder[$folderId] ?? [];
			// a set holding nothing the user may hand out is a set they cannot choose
			if ($templateIds === [])
			{
				continue;
			}

			$items[] = new EntitySelector\Item([
				'id' => self::makeFolderId($folderId),
				'entityId' => self::ENTITY_ID,
				'entityType' => 'folder',
				'title' => $folder->title,
				'subtitle' => Loc::getMessage(
					'SIGN_INTEGRATION_UI_ENTITYSELECTOR_TEMPLATEPROVIDER_FOLDER_TEMPLATE_COUNT',
					['#COUNT#' => count($templateIds)],
				),
				'searchable' => true,
				'hidden' => false,
				'tabs' => [self::TAB_ID],
				'customData' => [
					'type' => 'folder',
					'folderId' => $folderId,
					'templateIds' => $templateIds,
					'templateCount' => count($templateIds),
				],
			]);
		}

		return $items;
	}

	/**
	 * @return EntitySelector\Item[]
	 */
	private function makeTemplateItems(TemplateCollection $templates): array
	{
		$items = [];
		foreach ($templates as $template)
		{
			$items[] = new EntitySelector\Item([
				'id' => (int)$template->id,
				'entityId' => self::ENTITY_ID,
				'entityType' => 'template',
				'title' => $template->title,
				'searchable' => true,
				'hidden' => false,
				'tabs' => [self::TAB_ID],
				'customData' => [
					'type' => 'template',
					'templateIds' => [(int)$template->id],
					'templateCount' => 1,
				],
			]);
		}

		return $items;
	}

	/**
	 * What each set stands for: the templates inside it the user may hand out. The composition is read
	 * for the whole page of folders at once - a set is as often five documents as one - and the sizes
	 * of the sets are counted before that read: a set that does not fit under the ceiling whole is left
	 * without a composition, and a set without one is not shown at all.
	 *
	 * @param list<int> $folderIds
	 *
	 * @return array<int, list<int>>
	 */
	private function loadFolderCompositions(array $folderIds): array
	{
		$folderService = Container::instance()->getTemplateFolderService();
		$plan = FolderCompositionPlan::within(
			$folderIds,
			$folderService->countTemplatesInFolders($folderIds),
			self::FOLDER_TEMPLATES_LIMIT,
		);
		if ($plan->folderIds === [])
		{
			return [];
		}

		$templates = $folderService->getTemplatesInFolders($plan->folderIds, $plan->limit);

		$compositions = [];
		foreach ($this->filterAccessibleTemplates($this->filterIssuable($templates)) as $template)
		{
			if ($template->folderId !== null && $template->id !== null)
			{
				$compositions[$template->folderId][] = (int)$template->id;
			}
		}

		return $compositions;
	}

	private function filterIssuable(TemplateCollection $templates): TemplateCollection
	{
		return $this->handOutTemplateService()->filterIssuable($templates);
	}

	/**
	 * The rights are checked over the loaded templates and not only through the filter of the query: the
	 * filter cuts a list, and this cuts what a substituted identifier could bring into the dialog.
	 */
	private function filterAccessibleTemplates(TemplateCollection $templates): TemplateCollection
	{
		$accessController = $this->templateAccessController ??= new AccessController($this->currentUserId);
		$accessService = Container::instance()->getTemplateAccessService();

		$accessible = [];
		foreach ($templates as $template)
		{
			if ($accessService->hasAccessToRead($template, $accessController))
			{
				$accessible[] = $template;
			}
		}

		return new TemplateCollection(...$accessible);
	}

	private function applyTemplatePermissionFilter(ConditionTree $filter): ConditionTree
	{
		return Container::instance()->getTemplateAccessService()->prepareQueryFilterByTemplatePermission(
			$filter,
			SignPermissionDictionary::SIGN_B2E_TEMPLATE_READ,
		);
	}

	/**
	 * The query comes from the user, so the wildcards of the pattern are escaped: otherwise a single `%`
	 * turns the search into a full listing of the section.
	 *
	 * The pattern is deliberately open on both ends: a document is looked for by a word out of the
	 * middle of its title far more often than by the beginning of it, and an index over the title would
	 * not serve that anyway. What keeps the cost of it bounded is what stands around the search - the
	 * filter of the rights narrows the query before it runs, both lists are cut to `DEFAULT_LIMIT`, and
	 * the catalogue of the templates of a portal is counted in tens. None of that holds for a table
	 * that grows with the work of the portal, so this pattern must not travel to one.
	 */
	private function makeSearchPattern(string $query): string
	{
		$query = mb_substr($query, 0, self::SEARCH_QUERY_MAX_LENGTH);
		$escaped = str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $query);

		return '%' . $escaped . '%';
	}

	private function handOutTemplateService(): HandOutTemplateService
	{
		return Container::instance()->getHandOutTemplateService();
	}
}
