<?php

namespace Bitrix\Disk\Document\OnlyOffice;

use Bitrix\Disk\Analytics\Enum\DocumentTypeEnum;
use Bitrix\Disk\Document\Flipchart\BoardService;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Integration\Collab\CollabDocumentCreationService;
use Bitrix\Disk\User;
use Bitrix\Main\Analytics\AnalyticsEvent;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

final class CreateBlankDocumentScenario
{
	public const ERROR_ACCESS_DENIED = 'disk_document_create_access_denied';

	/**
	 * @var int
	 */
	private $userId;
	/**
	 * @var string
	 */
	private $language;

	public function __construct(int $userId, string $language)
	{
		$this->userId = $userId;
		$this->language = $language;
	}

	protected function getDefaultFolderForUser(): Folder
	{
		$userStorage = Driver::getInstance()->getStorageByUserId($this->userId);

		return $userStorage->getFolderForCreatedFiles();
	}

	public function createBlank(
		string $typeFile,
		Folder $targetFolder,
		array $analytics = [],
		bool $shouldCheckUnifiedLink = false,
	): Result
	{
		// A collaber names a folder only inside a collab storage: their own storage is hidden from them.
		// A link to a folder counts by the storage of the folder it leads to.
		$collabDocumentCreationService = ServiceLocator::getInstance()->get(CollabDocumentCreationService::class);
		$realFolder = $targetFolder->getRealObject();
		if (
			$collabDocumentCreationService->isCollaberUserById($this->userId)
			&& !$collabDocumentCreationService->isFolderInCollabStorage(
				$realFolder instanceof Folder ? $realFolder : $targetFolder,
			)
		)
		{
			return (new Result())->addError(new Error('Wrong target folder for collab user'));
		}

		return $this->createBlankInFolder($typeFile, $targetFolder, $analytics, $shouldCheckUnifiedLink);
	}

	private function createBlankInFolder(
		string $typeFile,
		Folder $targetFolder,
		array $analytics,
		bool $shouldCheckUnifiedLink,
	): Result
	{
		$result = new Result();

		$storage = $targetFolder->getStorage();
		if (!$targetFolder->canAdd($storage->getSecurityContext($this->userId, $shouldCheckUnifiedLink)))
		{
			if ($typeFile === 'board')
			{
				return $result->addError(new Error('Bad rights. Could not add file to the folder.'));
			}

			Loc::loadMessages(__FILE__);

			return $result->addError(new Error(
				Loc::getMessage('DISK_DOCUMENT_CREATE_ACCESS_DENIED', language: $this->language),
				self::ERROR_ACCESS_DENIED,
			));
		}

		if ($typeFile === 'board')
		{
			return BoardService::createNewDocument(User::loadById($this->userId), $targetFolder);
		}

		$fileData = new BlankFileData($typeFile, $this->language);

		// The document is added to the Disk by the user, so it is written like anything else they
		// add: a format the portal restricts is refused here, in the "Add" menu, and the refusal
		// travels back to the interface through the errors of the folder.
		$newFile = $targetFolder->uploadFile(
			\CFile::makeFileArray($fileData->getSrc()),
			[
				'NAME' => $fileData->getName(),
				'CREATED_BY' => $this->userId,
			],
			[],
			true,
		);

		if (!$newFile)
		{
			$result->addErrors($targetFolder->getErrors());

			return $result;
		}

		Application::getInstance()->addBackgroundJob(function () use ($newFile, $analytics) {
			$analyticsEvent = (new AnalyticsEvent(
				event: 'create',
				tool: 'docs',
				category: 'docs',
			))
				->setP4("fileId_{$newFile->getId()}")
			;

			$cElement = $analytics['c_element'] ?? null;

			if (is_string($cElement))
			{
				$analyticsEvent->setElement($cElement);
			}

			$openFromDetail = $analytics['p2'] ?? null;

			if (is_string($openFromDetail))
			{
				$analyticsEvent->setP2($openFromDetail);
			}

			$docType = DocumentTypeEnum::getByExtension($newFile->getExtension());

			if ($docType instanceof DocumentTypeEnum)
			{
				$analyticsEvent->setP3($docType->value);
			}

			$analyticsEvent->send();
		});

		$result->setData([
			'file' => $newFile,
		]);

		return $result;
	}

	public function createBlankInDefaultFolder(
		string $typeFile,
		array $analytics = [],
	): Result
	{
		// Without a folder the document goes to the user's "Created files", collaber or not: a collaber's
		// attachments to a comment are kept in their own storage as well.
		return $this->createBlankInFolder($typeFile, $this->getDefaultFolderForUser(), $analytics, false);
	}
}
