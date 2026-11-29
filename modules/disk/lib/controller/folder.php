<?php

namespace Bitrix\Disk\Controller;

use Bitrix\Disk;
use Bitrix\Disk\Controller\DataProviders\ChildrenDataProvider;
use Bitrix\Disk\Internal\Command\BaseObject\AddSubFolderCommand;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkUrl;
use Bitrix\Disk\Internals\Error\Error;
use Bitrix\Disk\ZipNginx;
use Bitrix\Main\ArgumentTypeException;
use Bitrix\Main\Command\Exception\CommandException;
use Bitrix\Main\Command\Exception\CommandValidationException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\AutoWire\ExactParameter;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Engine\Response\DataType\Page;
use Bitrix\Main\NotImplementedException;
use Bitrix\Main\Request;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Main\Engine\Response;

class Folder extends BaseObject
{
	protected UnifiedLinkAccessService $unifiedLinkAccessService;
	protected UnifiedLinkUrl $unifiedLinkUrl;

	public function __construct(?Request $request = null)
	{
		parent::__construct($request);

		$serviceLocator = ServiceLocator::getInstance();
		$this->unifiedLinkAccessService = $serviceLocator->get(UnifiedLinkAccessService::class);
		$this->unifiedLinkUrl = $serviceLocator->get(UnifiedLinkUrl::class);
	}

	public function configureActions()
	{
		$configureActions = parent::configureActions();
		$configureActions['downloadArchive'] = [
			'-prefilters' => [
				ActionFilter\Csrf::class,
			],
			'+prefilters' => [
				new ActionFilter\CloseSession(),
			],
		];

		return $configureActions;
	}

	public function getPrimaryAutoWiredParameter()
	{
		return new ExactParameter(Disk\Folder::class, 'folder', function($className, $id){
			return Disk\Folder::loadById($id);
		});
	}

	public function getAction(Disk\Folder $folder)
	{
		return $this->get($folder);
	}

	protected function get(Disk\BaseObject $folder)
	{
		if (!$folder instanceof Disk\Folder)
		{
			throw new ArgumentTypeException('folder', Disk\Folder::class);
		}

		$data = parent::get($folder);
		$data['folder'] = $data['object'];
		unset($data['object']);

		return $data;
	}

	/**
	 * Creates new folder.
	 * @param Disk\Folder $folder Destination folder to add new folder.
	 * @param string $name Name of new folder.
	 * @param CurrentUser $currentUser Current user, autowired automatically.
	 * @param bool $generateUniqueName Should be true if you want to generate unique name for folder.
	 * @param bool $autoCorrect Should be true if you want to replace invalid characters in name instead of a refusal.
	 * @return array|null
	 * @throws ArgumentTypeException
	 * @throws CommandException
	 * @throws CommandValidationException
	 */
	public function addSubFolderAction(
		Disk\Folder $folder,
		string $name,
		CurrentUser $currentUser,
		bool $generateUniqueName = false,
		bool $autoCorrect = false,
	): ?array
	{
		$result = (new AddSubFolderCommand(
			folder: $folder,
			name: $name,
			createdBy: (int)$currentUser->getId(),
			generateUniqueName: $generateUniqueName,
			autoCorrect: $autoCorrect,
		))->run();

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$subFolder = $result->getData()['folder'];

		return $this->get($subFolder);
	}

	/**
	 * Returns children of folder.
	 * @param Disk\Folder $folder Destination folder to get children.
	 * @param CurrentUser $currentUser Current user, autowired automatically.
	 * @param string|null $search Search string.
	 * @param bool $showRights Should be true if you want to show rights for each element.
	 * @param array $context Additional context for recognizing folderType. Necessary when user deep in folder tree.
	 * @param array $order How to sort elements. For example: ['NAME' => 'ASC']
	 * @param PageNavigation|null $pageNavigation Autowired automatically. Describe how to slice elements.
	 * @return Page|null
	 * @throws NotImplementedException
	 * @see \Bitrix\DiskMobile\Controller\Folder::getChildrenAction()
	 */
	public function getChildrenAction(
		Disk\Folder $folder,
		CurrentUser $currentUser,
		?string $search = null,
		string $searchScope = 'currentFolder',
		bool $showRights = false,
		array $context = [],
		array $order = [],
		?PageNavigation $pageNavigation = null,
	): ?Response\DataType\Page
	{
		$childrenDataProvider = new ChildrenDataProvider();
		$result = $childrenDataProvider->getChildren($folder, $currentUser, $search, $searchScope, $showRights, $context, $order, $pageNavigation);

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$data = $result->getData();

		return new Response\DataType\Page('children', $data['children'], $data['total']);
	}

	public function copyToAction(Disk\Folder $folder, Disk\Folder $toFolder)
	{
		return $this->copyTo($folder, $toFolder);
	}

	public function moveToAction(Disk\Folder $folder, Disk\Folder $toFolder)
	{
		return $this->move($folder, $toFolder);
	}

	public function renameAction(Disk\Folder $folder, $newName, $autoCorrect = false)
	{
		return $this->rename($folder, $newName, $autoCorrect);
	}

	public function markDeletedAction(Disk\Folder $folder)
	{
		$this->markDeleted($folder);
	}

	public function deleteTreeAction(Disk\Folder $folder)
	{
		return $this->deleteFolder($folder);
	}

	public function restoreAction(Disk\BaseObject $folder)
	{
		return $this->restore($folder);
	}

	public function generateExternalLinkAction(Disk\Folder $folder)
	{
		return $this->generateExternalLink($folder);
	}

	public function disableExternalLinkAction(Disk\Folder $folder)
	{
		return $this->disableExternalLink($folder);
	}
	
	public function getAllowedOperationsRightsAction(Disk\Folder $folder)
	{
		$uls = $this->unifiedLinkUrl->getUlsFromRequest($this->request);

		$shouldCheckUnifiedLink
			= is_string($uls)
			&& $this->unifiedLinkAccessService->validateUlsForObjectId(
				objectId: $folder->getRealObjectId(),
				uls: $uls,
			);

		return $this->getAllowedOperationsRights($folder, $shouldCheckUnifiedLink);
	}

	public function checkFileLimitAction(Disk\Folder $folder): ?array
	{
		$isFileLimitExceeded = false;
		$skippedCount = 0;

		$storage = $folder->getStorage();

		if ($storage)
		{
			$shouldCheckUnifiedLink = $this->shouldCheckUnifiedLink($folder);
			$securityContext = $storage->getCurrentUserSecurityContext($shouldCheckUnifiedLink);

			if (ZipNginx\Archive::isFileLimitExceededByFolder($folder, $securityContext))
			{
				$isFileLimitExceeded = true;
			}
			else
			{
				$verdict = $this->inspectFolderDescendants($folder, $securityContext, $shouldCheckUnifiedLink);
				if (!$verdict->allowed)
				{
					$this->addError($verdict->getError() ?? new Error('Could not download folder.'));

					return null;
				}

				$skippedCount = $verdict->skippedFileCount;
			}
		}
		else
		{
			$isFileLimitExceeded = true;
		}

		return [
			'isFileLimitExceeded' => $isFileLimitExceeded,
			'skippedCount' => $skippedCount,
		];
	}

	public function downloadArchiveAction(Disk\Folder $folder): ?ZipNginx\Archive
	{
		if (!ZipNginx\Configuration::isEnabled())
		{
			$this->addError(new Error('Work with mod_zip is disabled in module settings.'));

			return null;
		}

		$storage = $folder->getStorage();
		if (!$storage)
		{
			$this->addError(new Error('Could not find storage for folder.'));

			return null;
		}

		$shouldCheckUnifiedLink = $this->shouldCheckUnifiedLink($folder);
		$securityContext = $storage->getCurrentUserSecurityContext($shouldCheckUnifiedLink);

		if (!$folder->canDownload($securityContext))
		{
			$this->addError(new Error('Could not download folder.'));

			return null;
		}

		$verdict = $this->inspectFolderDescendants($folder, $securityContext, $shouldCheckUnifiedLink);
		if (!$verdict->allowed)
		{
			$this->addError($verdict->getError() ?? new Error('Could not download folder.'));

			return null;
		}

		return ZipNginx\Archive::createFromFolder($folder, $securityContext);
	}

	private function inspectFolderDescendants(
		Disk\Folder $folder,
		Disk\Security\SecurityContext $securityContext,
		bool $shouldCheckUnifiedLink,
	): Disk\Internal\Service\Archive\ArchiveDownloadVerdict
	{
		$fileCount = 0;

		return $this->getArchiveDownloadAccessChecker()->inspectFoldersDescendants(
			folders: [$folder],
			securityContext: $securityContext,
			fileCount: $fileCount,
			shouldUseRightsCheck: !$shouldCheckUnifiedLink,
			shouldFollowFolderLinks: true,
		);
	}

	protected function getArchiveDownloadAccessChecker(): Disk\Internal\Service\Archive\ArchiveDownloadAccessChecker
	{
		return new Disk\Internal\Service\Archive\ArchiveDownloadAccessChecker();
	}

	private function shouldCheckUnifiedLink(Disk\Folder $folder): bool
	{
		$uls = $this->unifiedLinkUrl->getUlsFromRequest($this->request);

		return is_string($uls)
			&& $this->unifiedLinkAccessService->validateUlsForObjectId(
				objectId: $folder->getRealObjectId(),
				uls: $uls,
			);
	}
}
