<?php

namespace Bitrix\Disk\Controller;

use Bitrix\Disk;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Infrastructure\Controller\HtmlViewerRefusalResponse;
use Bitrix\Disk\Internal\Service\HtmlViewerService;
use Bitrix\Disk\Internal\Service\UnifiedLink\AttachedFileEditRestriction;
use Bitrix\Disk\Internal\Service\MarkdownRenderService;
use Bitrix\Disk\Internal\Service\TiffPreviewService;
use Bitrix\Disk\Internals\Engine;
use Bitrix\Disk\Internals\Error\Error;
use Bitrix\Main;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\AutoWire\ExactParameter;
use Bitrix\Main\Engine\Response;

final class AttachedObject extends Engine\Controller
{
	use HtmlViewerRefusalResponse;

	public function configureActions()
	{
		$configureActions = parent::configureActions();

		$configureActions['download'] =
		$configureActions['showMarkdown'] = [
			'-prefilters' => [
				Main\Engine\ActionFilter\Csrf::class,
				Main\Engine\ActionFilter\Authentication::class,
			],
			'+prefilters' => [
				new Main\Engine\ActionFilter\Authentication(true),
				new Main\Engine\ActionFilter\CloseSession(),
			]
		];
		$configureActions['showHtml'] = $configureActions['showMarkdown'];
		$configureActions['showHtml']['+prefilters'] = array_values(array_filter(
			$configureActions['showHtml']['+prefilters'],
			static fn(object $filter): bool => !$filter instanceof Main\Engine\ActionFilter\Authentication,
		));
		$configureActions['showHtml']['-prefilters'][] = Engine\ActionFilter\CheckReadPermission::class;
		$configureActions['showHtml']['+prefilters'][] = new Engine\ActionFilter\CheckHtmlViewerReadPermission();
		$configureActions['showHtml']['+prefilters'][] = new Main\Engine\ActionFilter\HttpMethod([
			Main\Engine\ActionFilter\HttpMethod::METHOD_GET,
		]);
		$configureActions['showTiffPreview'] = $configureActions['showMarkdown'];
		$configureActions['showTiffPreview']['+prefilters'][] = new Main\Engine\ActionFilter\HttpMethod([
			Main\Engine\ActionFilter\HttpMethod::METHOD_GET,
		]);

		return $configureActions;
	}

	public function getPrimaryAutoWiredParameter()
	{
		return new ExactParameter(Disk\AttachedObject::class, 'attachedObject', function($className, $id){
			return Disk\AttachedObject::loadById($id);
		});
	}

	/**
	 * Returns default pre-filters for action.
	 * @return array
	 */
	protected function getDefaultPreFilters()
	{
		$defaultPreFilters = parent::getDefaultPreFilters();
		$defaultPreFilters[] = new Engine\ActionFilter\CheckReadPermission();

		return $defaultPreFilters;
	}

	/**
	 * @param array $allowEditValues Array with key: attached object id => value for allow editing.
	 * @param Main\Engine\CurrentUser $currentUser
	 * @return array
	 */
	public function changeAllowEditAction(
		array $allowEditValues,
		Main\Engine\CurrentUser $currentUser
	)
	{
		if (empty($allowEditValues))
		{
			return [];
		}

		$ids = \array_keys($allowEditValues);
		$attachedObjects = Disk\Type\AttachedObjectCollection::createByIds(...$ids);

		$changed = [];
		foreach ($attachedObjects as $attachedObject)
		{
			if ((int)$attachedObject->getCreatedBy() !== (int)$currentUser->getId())
			{
				continue;
			}

			if (!$attachedObject->isEditable())
			{
				continue;
			}

			if (!$attachedObject->canRead($currentUser->getId()))
			{
				continue;
			}

			if (!isset($allowEditValues[$attachedObject->getId()]))
			{
				continue;
			}

			$wasAllowEdit = (bool)$attachedObject->getAllowEdit();
			$attachedObject->changeAllowEdit((bool)$allowEditValues[$attachedObject->getId()]);
			$changed[$attachedObject->getId()] = $attachedObject->getAllowEdit();
			if ($wasAllowEdit && !$attachedObject->getAllowEdit())
			{
				(new AttachedFileEditRestriction())->applyTo($attachedObject);
			}
		}

		return [
			'changedAttachedObjects' => $changed,
		];
	}

	public function copyToMeAction(Disk\AttachedObject $attachedObject)
	{
		$currentUserId = $this->getCurrentUser()->getId();
		if (!$this->canCopyToMe($attachedObject, $currentUserId))
		{
			$this->addError(new Error('Could not copy file to storage for current user'));

			return null;
		}

		$userStorage = Driver::getInstance()->getStorageByUserId($currentUserId);
		if (!$userStorage)
		{
			$this->addError(new Error('Could not find storage for current user'));

			return;
		}

		$folder = $userStorage->getFolderForSavedFiles();
		if (!$folder)
		{
			$this->addError(new Error('Could not find folder for created files'));

			return;
		}

		$file = $attachedObject->getFile();
		if (!$file)
		{
			$this->addError(new Error('Could not find file to copy'));

			return;
		}

		if ($attachedObject->isSpecificVersion())
		{
			$newFile = $attachedObject->getVersion()?->createNewFile($folder, $currentUserId, true);
			if (!$newFile)
			{
				$this->addError(new Error('Could not copy file to storage for current user'));

				return;
			}

			return (new File())->getAction($newFile);
		}

		//so, now we don't copy links in the method copyTo. But here we have to copy content.
		//And after we set name to new object as it was on link.
		$newFile = $file->getRealObject()->copyTo($folder, $currentUserId, true);
		if ($file->getRealObject()->getName() != $file->getName())
		{
			$newFile->renameInternal($file->getName(), true);
		}

		if (!$newFile)
		{
			$this->addError(new Error('Could not copy file to storage for current user'));

			return;
		}

		return (new File())->getAction($newFile);
	}

	private function canCopyToMe(Disk\AttachedObject $attachedObject, int $userId): bool
	{
		return $attachedObject->canDownload($userId);
	}

	public function runPreviewGenerationAction(Disk\AttachedObject $attachedObject)
	{
		$file = $attachedObject->getFile();
		if (!$file)
		{
			$this->addError(new Error('Could not find file'));

			return;
		}

		if (Disk\Integration\TransformerManager::transformToView($file))
		{
			return [
				'previewGeneration' => [
					'status' => Disk\View\Base::TRANSFORM_STATUS_SUCCESS,
					'data' => [
						'pullTag' => Disk\Integration\TransformerManager::subscribe(
							$file->getId(),
							$this->getCurrentUser()->getId(),
						),
					],
				],
			];
		}

		return [
			'previewGeneration' => [
				'status' => Disk\View\Base::TRANSFORM_STATUS_NOT_ALLOWED,
			],
		];
	}

	public function downloadAction(Disk\AttachedObject $attachedObject)
	{
		$file = $attachedObject->getFile();
		if (!$file)
		{
			$this->addError(new Error('Could not find file'));

			return;
		}

		if (!$attachedObject->canDownload($this->getCurrentUser()->getId()))
		{
			$this->addError(new Error('Could not download file'));

			return null;
		}

		$fileId = $attachedObject->getFileId();
		if (!$fileId)
		{
			$this->addError(new Error('Could not find file'));

			return null;
		}

		$response = Response\BFile::createByFileId($fileId, $attachedObject->getName());
		$response->setCacheTime(Disk\Configuration::DEFAULT_CACHE_TIME);

		return $response;
	}

	public function showMarkdownAction(Disk\AttachedObject $attachedObject): ?array
	{
		if (!Disk\Configuration::isEnabledMarkdownViewer())
		{
			$this->addError(new Error('Markdown viewer is disabled by configuration.', MarkdownRenderService::ERROR_VIEWER_DISABLED));

			return null;
		}

		// The attached object itself carries the revision: a version-pinned attach renders that
		// version, otherwise the current file. Access is already enforced by CheckReadPermission.
		$service = new MarkdownRenderService();
		if ($attachedObject->isSpecificVersion())
		{
			$version = $attachedObject->getVersion();
			if ($version === null)
			{
				$this->addError(new Error('Attached object is marked as a specific version but it could not be loaded.', 'DISK_MARKDOWN_VERSION_NOT_FOUND'));

				return null;
			}
			$result = $service->renderByVersion($version);
		}
		else
		{
			$file = $attachedObject->getFile();
			if ($file === null)
			{
				$this->addError(new Error('Attached object has no underlying file to render.', 'DISK_MARKDOWN_FILE_NOT_FOUND'));

				return null;
			}
			$result = $service->renderByFile($file);
		}

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	public function showHtmlAction(Disk\AttachedObject $attachedObject): Main\HttpResponse
	{
		return ServiceLocator::getInstance()->get(HtmlViewerService::class)->showByAttachedObject($attachedObject);
	}

	public function showTiffPreviewAction(
		Disk\AttachedObject $attachedObject,
		?string $previewToken = null,
	): array|Response\BFile|null
	{
		$result = (new TiffPreviewService())->getByAttachedObject($attachedObject, $previewToken);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$data = $result->getData();

		return $data['response'] ?? $data;
	}
}
