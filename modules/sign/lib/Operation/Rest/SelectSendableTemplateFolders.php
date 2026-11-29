<?php

namespace Bitrix\Sign\Operation\Rest;

use Bitrix\Main;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Sign\Access\AccessController;
use Bitrix\Sign\Access\AccessController\AccessControllerFactory;
use Bitrix\Sign\Access\ActionDictionary;
use Bitrix\Sign\Access\Permission\SignPermissionDictionary;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Item;
use Bitrix\Sign\Repository\Document\TemplateFolderRelationRepository;
use Bitrix\Sign\Repository\Document\TemplateFolderRepository;
use Bitrix\Sign\Repository\Document\TemplateRepository;
use Bitrix\Sign\Result\Operation\Rest\SelectSendableTemplateFoldersResult;
use Bitrix\Sign\Result\Result;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\Sign\Document\Template\AccessService;
use Bitrix\Sign\Type\Template\EntityType;
use Psr\Log\LoggerInterface;

/**
 * Bundles the current user may send by: an active readable folder whose 1 to MAX_TEMPLATES relations each hold
 * a template of sign.b2e.template.list, all for one own company. The limit counts examined candidates, the last
 * of them is the cursor. Folders and templates use separate access controllers: a controller caches by id.
 */
final class SelectSendableTemplateFolders implements Contract\Operation
{
	public const MAX_LIMIT = 50;
	public const MAX_TEMPLATES = 50;
	public const TEMPLATE_BUDGET = 500;

	private readonly int $limit;
	private readonly TemplateFolderRepository $templateFolderRepository;
	private readonly TemplateFolderRelationRepository $templateFolderRelationRepository;
	private readonly TemplateRepository $templateRepository;
	private readonly AccessService $accessService;
	private readonly AccessControllerFactory $accessControllerFactory;
	private readonly LoggerInterface $logger;

	public function __construct(
		int $limit,
		private readonly int $afterId = 0,
		private readonly ?int $folderId = null,
		?TemplateFolderRepository $templateFolderRepository = null,
		?TemplateFolderRelationRepository $templateFolderRelationRepository = null,
		?TemplateRepository $templateRepository = null,
		?AccessService $accessService = null,
		?AccessControllerFactory $accessControllerFactory = null,
		?LoggerInterface $logger = null,
	)
	{
		$container = Container::instance();

		$this->limit = max(1, min($limit, self::MAX_LIMIT));
		$this->templateFolderRepository = $templateFolderRepository ?? $container->getTemplateFolderRepository();
		$this->templateFolderRelationRepository = $templateFolderRelationRepository
			?? $container->getTemplateFolderRelationRepository()
		;
		$this->templateRepository = $templateRepository ?? $container->getDocumentTemplateRepository();
		// the service of the container keeps its first user, and a deferred batch serves several users
		$this->accessService = $accessService ?? new AccessService();
		$this->accessControllerFactory = $accessControllerFactory ?? $container->getAccessControllerFactory();
		$this->logger = $logger ?? $container->getLogger('Operation');
	}

	public function launch(): Main\Result|SelectSendableTemplateFoldersResult
	{
		$userId = (int)CurrentUser::get()->getId();
		$folderAccessController = $this->accessControllerFactory->createByUserId($userId);
		$templateAccessController = $this->accessControllerFactory->createByUserId($userId);
		if ($folderAccessController === null || $templateAccessController === null)
		{
			return Result::createByErrorData('No current user to select the template folders for');
		}

		$candidates = $this->templateFolderRepository
			->listVisible($this->withReadPermission($this->makePositionFilter()), $this->limit + 1)
			->toArray()
		;
		$hasMore = count($candidates) > $this->limit;
		$candidates = array_slice($candidates, 0, $this->limit);

		$readableIds = $this->filterReadableFolderIds($candidates, $folderAccessController, $userId);
		$counts = $this->templateFolderRelationRepository->countByParentIdsAndType(
			array_keys($readableIds),
			EntityType::TEMPLATE,
		);

		$foldersToRead = [];
		$budget = self::TEMPLATE_BUDGET;
		$lastExaminedId = null;
		foreach ($candidates as $folder)
		{
			$count = $counts[$folder->id] ?? 0;
			$isRefusedUnread = !isset($readableIds[$folder->id]) || $count < 1 || $count > self::MAX_TEMPLATES;
			if (!$isRefusedUnread)
			{
				if ($count > $budget)
				{
					$hasMore = true;

					break;
				}
				$budget -= $count;
				$foldersToRead[] = $folder;
			}
			$lastExaminedId = (int)$folder->id;
		}

		return new SelectSendableTemplateFoldersResult(
			$this->describeSendable($foldersToRead, $counts, $templateAccessController, $userId),
			$hasMore,
			$lastExaminedId,
		);
	}

	private function makePositionFilter(): ConditionTree
	{
		return $this->folderId === null
			? Query::filter()->where('ID', '>', $this->afterId)
			: Query::filter()->where('ID', $this->folderId)
		;
	}

	private function withReadPermission(ConditionTree $filter): ConditionTree
	{
		return $this->accessService->prepareQueryFilterByTemplatePermission(
			$filter,
			SignPermissionDictionary::SIGN_B2E_TEMPLATE_READ,
		);
	}

	/**
	 * @param list<Item\Document\TemplateFolder> $folders
	 *
	 * @return array<int, true>
	 */
	private function filterReadableFolderIds(
		array $folders,
		AccessController $folderAccessController,
		int $userId,
	): array
	{
		if ($folders === [])
		{
			return [];
		}

		$readableIds = $folderAccessController->filterAccessibleIds(
			[ActionDictionary::ACTION_B2E_TEMPLATE_READ],
			$folders,
		);

		$droppedIds = [];
		foreach ($folders as $folder)
		{
			if (!isset($readableIds[$folder->id]))
			{
				$droppedIds[] = (int)$folder->id;
			}
		}
		if ($droppedIds !== [])
		{
			$this->logger->warning(
				'Template folders {folderIds} passed the permission filter of the query'
				. ' and failed the access check of user {userId}',
				[
					'folderIds' => implode(', ', $droppedIds),
					'userId' => $userId,
				],
			);
		}

		return $readableIds;
	}

	/**
	 * @param list<Item\Document\TemplateFolder> $folders
	 * @param array<int, int> $counts relations of each folder counted before the read
	 *
	 * @return list<array>
	 */
	private function describeSendable(
		array $folders,
		array $counts,
		AccessController $templateAccessController,
		int $userId,
	): array
	{
		if ($folders === [])
		{
			return [];
		}

		$folderIds = array_map(static fn(Item\Document\TemplateFolder $folder): int => (int)$folder->id, $folders);
		$templatesByFolderId = $this->templateRepository->listSendableCompanyTemplatesByFolderIds(
			$folderIds,
			$this->withReadPermission(Query::filter()),
			// a relation moved in after the count is read along and refuses its folder instead of cutting another
			array_sum(array_intersect_key($counts, array_flip($folderIds))) + 1,
		);

		$completeFolders = array_filter(
			$folders,
			static fn(Item\Document\TemplateFolder $folder): bool =>
				self::isComplete($templatesByFolderId[$folder->id] ?? [], $counts[$folder->id]),
		);
		$templates = [];
		foreach ($completeFolders as $folder)
		{
			array_push($templates, ...array_values($templatesByFolderId[$folder->id]));
		}
		$itemsByTemplateId = (new DescribeSendableTemplates(
			$templates,
			$templateAccessController,
			$userId,
			logger: $this->logger,
		))->launch()->itemsByTemplateId;

		$sendable = [];
		foreach ($completeFolders as $folder)
		{
			$items = $this->collectItemsOfOneOwnCompany($templatesByFolderId[$folder->id], $itemsByTemplateId);
			if ($items !== null)
			{
				$sendable[] = [
					'id' => (int)$folder->id,
					'title' => $folder->title,
					'companyId' => (int)$items[0]['companyId'],
					'companyName' => (string)$items[0]['companyName'],
					'templates' => $items,
				];
			}
		}

		return $sendable;
	}

	/**
	 * Every relation counted holds a sendable template, and none has come in or gone since the count.
	 *
	 * @param array<int, Item\Document\Template|null> $templates
	 */
	private static function isComplete(array $templates, int $count): bool
	{
		return count($templates) === $count && !in_array(null, $templates, true);
	}

	/**
	 * @param array<int, Item\Document\Template> $templates
	 * @param array<int, array> $itemsByTemplateId descriptions of the templates that passed the access check
	 *
	 * @return list<array>|null null when a template is dropped or its company is missing, foreign or another one
	 */
	private function collectItemsOfOneOwnCompany(array $templates, array $itemsByTemplateId): ?array
	{
		$items = [];
		foreach ($templates as $template)
		{
			$item = $itemsByTemplateId[$template->id] ?? null;
			if ($item === null || $item['companyId'] === null || $item['companyName'] === null)
			{
				return null;
			}
			$items[] = $item;
		}

		$companyIds = array_unique(array_column($items, 'companyId'));

		return count($companyIds) === 1 ? $items : null;
	}
}
