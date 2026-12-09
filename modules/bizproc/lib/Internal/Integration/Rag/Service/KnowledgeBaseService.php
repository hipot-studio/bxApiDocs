<?php
declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Integration\Rag\Service;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Error;
use Bitrix\Bizproc\Internal\Integration\Rag\Repository\KnowledgeBaseTemplateBindingRepository;
use Bitrix\Bizproc\Internal\Integration\Rag\Result\KnowledgeBaseCreateResult;
use Bitrix\Bizproc\Internal\Integration\Rag\Result\KnowledgeBaseGetInfoResult;
use Bitrix\Bizproc\Internal\Integration\Rag\Result\KnowledgeBaseInfoResult;
use Bitrix\Bizproc\Internal\Integration\Rag\Result\KnowledgeBaseNoteResult;
use Bitrix\Bizproc\Internal\Integration\Rag\Exception\NoteUnavailableException;
use Bitrix\Bizproc\Internal\Integration\UI\UploaderHelper;
use Bitrix\Bizproc\Result;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\SystemException;
use Bitrix\Main\Validation\ValidationService;
use Bitrix\Rag\Public\Dto\CreateKnowledgeBaseDto;
use Bitrix\Rag\Public\Dto\UpdateKnowledgeBaseDto;
use Bitrix\Rag\Public\Service\KnowledgeBasePublicService;
use Bitrix\Rag\Public\Service\SourceSyncPublicService;
use Bitrix\Rag\Public\Dto\SectionRefDto;
use Bitrix\Rag\Internal\Enum\SectionKind;
use Bitrix\Rag\Internal\Exception\SourceSyncLimitExceededException;
use Bitrix\Rag\Internal\Exception\SourceSyncNotAvailableException;
use Bitrix\Rag\Public\Exception\NoteSyncUnsupportedException;

class KnowledgeBaseService
{
	private ?KnowledgeBasePublicService $ragModuleBaseService = null;

	public function __construct(
		protected ValidationService $validationService,
		protected RagService $ragService,
		protected KnowledgeBaseFileService $fileService,
		protected KnowledgeBaseAccessService $accessService,
		protected KnowledgeBaseTemplateBindingRepository $bindingRepository,
		private ?NoteCollectionService $noteCollectionService = null,
		private ?SourceSyncPublicService $sourceSyncService = null,
		?KnowledgeBasePublicService $ragModuleBaseService = null,
	)
	{
		if ($this->ragService->isAvailable())
		{
			$this->ragModuleBaseService = $ragModuleBaseService ?? ServiceLocator::getInstance()->get(KnowledgeBasePublicService::class);
		}
	}

	private function create(string $name, string $description, int $userId): \Bitrix\Main\Result|KnowledgeBaseCreateResult
	{
		if (!$this->ragService->isAvailable())
		{
			return $this->ragService->createErrorModuleResult();
		}

		$createDto = new CreateKnowledgeBaseDto(
			description: $description,
			name: $name,
			userId: $userId,
		);

		$result = $this->validationService->validate($createDto);
		if (!$result->isSuccess())
		{
			return $result;
		}

		try
		{
			$idDto = $this->ragModuleBaseService->createBase($createDto);

			return new KnowledgeBaseCreateResult(
				id: $idDto->id,
				uuid: $idDto->uuid,
			);
		}
		catch (SystemException $exception)
		{
			$message = Loc::getMessage('BIZPROC_INTERNAL_INTEGRATION_RAG_KNOWLEDGE_BASE_SERVICE_CREATE_ERROR');

			return Result::createError(new Error($message, $exception->getCode()));
		}
	}

	/**
	 * The base by its uid, with no question asked about who is asking: the callers are the server-side ones
	 * that hold the row of the template already, {@see \Bitrix\Bizproc\Internal\Grid\AiAgents\AiAgentsGridHelper::getRagFilesStatuses()}
	 * among them. Everything that takes a uid from a request goes through {@see self::getInfoForUser()}.
	 *
	 * @internal
	 */
	public function getInfo(string $uid): \Bitrix\Main\Result|KnowledgeBaseGetInfoResult
	{
		if (!$this->ragService->isAvailable())
		{
			return $this->ragService->createErrorModuleResult();
		}

		try
		{
			$info = $this->ragModuleBaseService->getBaseInfoByUuid($uid);

			return new KnowledgeBaseGetInfoResult($info);
		}
		catch (SystemException $exception)
		{
			$message = Loc::getMessage('BIZPROC_INTERNAL_INTEGRATION_RAG_KNOWLEDGE_BASE_SERVICE_GET_ERROR');

			return Result::createError(new Error($message, $exception->getCode()));
		}
	}

	/**
	 * The base of the agent, reachable to whoever manages that agent: the binding to the template is written
	 * here and nowhere else, so a base without one belongs to nobody.
	 */
	public function createWithFiles(
		string $name,
		string $description,
		array $fileIds,
		int $templateId,
		int $userId,
	): \Bitrix\Main\Result|KnowledgeBaseInfoResult
	{
		if (!$this->ragService->isAvailable())
		{
			return $this->ragService->createErrorModuleResult();
		}

		$result = $this->fileService->validateFilesCount(count($fileIds));
		if (!$result->isSuccess())
		{
			return $result;
		}

		[$tempFileIds] = UploaderHelper::splitFiles($fileIds);
		if (count($tempFileIds) !== count($fileIds))
		{
			$message = Loc::getMessage('BIZPROC_INTERNAL_INTEGRATION_RAG_KNOWLEDGE_BASE_SERVICE_INCORRECT_FILE_IDS');

			return $this->createErrorResultByMessage($message);
		}

		$pendingFiles = $this->fileService->getPendingFiles($tempFileIds, templateId: $templateId);
		$result = $this->fileService->validatePendingFiles($pendingFiles, $tempFileIds);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$result = $this->create(
			name: $name,
			description: $description,
			userId: $userId
		);
		if (!$result instanceof KnowledgeBaseCreateResult)
		{
			return $result;
		}

		$id = $result->id;
		$uid = $result->uuid;

		try
		{
			$this->bindingRepository->bind($uid, $templateId);
		}
		catch (ArgumentException|PersistenceException $exception)
		{
			// The binding is load-bearing: a base nobody is allowed to reach is worse than no base at all.
			$this->delete($id);

			$message = Loc::getMessage('BIZPROC_INTERNAL_INTEGRATION_RAG_KNOWLEDGE_BASE_SERVICE_CREATE_ERROR');

			return Result::createError(new Error($message, $exception->getCode()));
		}

		$fileIdReplaces = $this->fileService->getFileIdReplaceMap($pendingFiles);

		$fileSaveResult = $this->fileService->savePendingFiles($id, $userId, $pendingFiles, $uid);
		if (!$fileSaveResult->isSuccess())
		{
			$this->delete($id);

			return $fileSaveResult;
		}

		return new KnowledgeBaseInfoResult(
			uid: $uid,
			fileIds: $pendingFiles->getFileIds(),
			fileIdsReplaces: $fileIdReplaces,
		);
	}

	public function createFromNoteCollection(
		int $collectionId,
		int $userId,
		int $templateId,
	): \Bitrix\Main\Result|KnowledgeBaseNoteResult
	{
		if (!$this->ragService->isSourceSyncAvailable())
		{
			return $this->createNoteErrorResult('BIZPROC_INTERNAL_INTEGRATION_RAG_KNOWLEDGE_BASE_SERVICE_NOTE_RAG_UNAVAILABLE');
		}

		try
		{
			$collection = $this->getNoteCollectionService()->getAvailableCollection($collectionId);
			if ($collection === null)
			{
				return $this->createNoteErrorResult('BIZPROC_INTERNAL_INTEGRATION_RAG_KNOWLEDGE_BASE_SERVICE_NOTE_ACCESS_DENIED');
			}

			$knowledgeBaseId = $this->getSourceSyncService()
				->start([new SectionRefDto(SectionKind::Collection, $collectionId)], $userId)
			;

			$knowledgeBase = $this->ragModuleBaseService->getBaseInfo($knowledgeBaseId);
			$this->bindingRepository->bind($knowledgeBase->uuid, $templateId);

			return new KnowledgeBaseNoteResult($knowledgeBase->uuid);
		}
		catch (NoteUnavailableException|NoteSyncUnsupportedException)
		{
			return $this->createNoteErrorResult('BIZPROC_INTERNAL_INTEGRATION_RAG_KNOWLEDGE_BASE_SERVICE_NOTE_UNAVAILABLE');
		}
		catch (AccessDeniedException)
		{
			return $this->createNoteErrorResult('BIZPROC_INTERNAL_INTEGRATION_RAG_KNOWLEDGE_BASE_SERVICE_NOTE_ACCESS_DENIED');
		}
		catch (SourceSyncLimitExceededException)
		{
			return $this->createNoteErrorResult('BIZPROC_INTERNAL_INTEGRATION_RAG_KNOWLEDGE_BASE_SERVICE_NOTE_SOURCE_LIMIT_EXCEEDED');
		}
		catch (SourceSyncNotAvailableException)
		{
			return $this->createNoteErrorResult('BIZPROC_INTERNAL_INTEGRATION_RAG_KNOWLEDGE_BASE_SERVICE_NOTE_RAG_UNAVAILABLE');
		}
		catch (ArgumentException|PersistenceException|SystemException)
		{
			return $this->createNoteErrorResult('BIZPROC_INTERNAL_INTEGRATION_RAG_KNOWLEDGE_BASE_SERVICE_NOTE_SYNC_FAILED');
		}
	}

	private function getNoteCollectionService(): NoteCollectionService
	{
		return $this->noteCollectionService ??= new NoteCollectionService();
	}

	private function getSourceSyncService(): SourceSyncPublicService
	{
		return $this->sourceSyncService ??= ServiceLocator::getInstance()->get(SourceSyncPublicService::class);
	}

	/**
	 * The base of the agent as the user of the request may see it: the uid alone says nothing, so the pair of
	 * the uid and the template it is asked about is what the predicate answers.
	 */
	public function getInfoForUser(
		string $uid,
		int $templateId,
		int $userId,
		bool $isUserAdmin,
	): \Bitrix\Main\Result|KnowledgeBaseGetInfoResult
	{
		$result = $this->getInfo($uid);
		if (!$result instanceof KnowledgeBaseGetInfoResult)
		{
			return $result;
		}

		if (!$this->accessService->canManageInfo($result->info, $templateId, $userId, $isUserAdmin))
		{
			// The refusal is coded because the panel empties its selector on it alone: every other failure of
			// the load stays blocking, otherwise a single server error would silently unbind a living base.
			return Result::createError(ErrorMessage::ACCESS_DENIED->getCodedError());
		}

		return $result;
	}

	public function updateWithFiles(
		string $uid,
		int $templateId,
		string $name,
		string $description,
		array $fileIds,
		int $userId,
		bool $isUserAdmin = false,
	): \Bitrix\Main\Result|KnowledgeBaseInfoResult
	{
		if (!$this->ragService->isAvailable())
		{
			return $this->ragService->createErrorModuleResult();
		}

		// The right to the base comes first: a refusal of a foreign base must not depend on what was sent with it.
		$result = $this->getInfoForUser($uid, $templateId, $userId, $isUserAdmin);
		if (!$result instanceof KnowledgeBaseGetInfoResult)
		{
			return $result;
		}

		$info = $result->info;
		$id = $info->id;

		$result = $this->fileService->validateFilesCount(count($fileIds));
		if (!$result->isSuccess())
		{
			return $result;
		}

		[$tempFileIds, $persistentFileIds] = UploaderHelper::splitFiles($fileIds);
		$unknownFiles = array_diff($persistentFileIds, $info->fileIds);
		if (count($unknownFiles) > 0)
		{
			$message = Loc::getMessage('BIZPROC_INTERNAL_INTEGRATION_RAG_KNOWLEDGE_BASE_SERVICE_UNKNOWN_FILE_IDS', [
				'#FILE_IDS#' => implode(', ', $unknownFiles),
			]);

			return $this->createErrorResultByMessage($message);
		}

		$pendingFiles = $this->fileService->getPendingFiles($tempFileIds, $uid, $templateId);
		$result = $this->fileService->validatePendingFiles($pendingFiles, $tempFileIds);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$result = $this->update(
			id: $id,
			name: $name,
			description: $description,
			userId: $userId,
		);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$filesToDelete = array_diff($info->fileIds, $persistentFileIds);
		$result = $this->fileService->deleteMany($id, $userId, $filesToDelete, $uid);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$fileIdReplaces = $this->fileService->getFileIdReplaceMap($pendingFiles);
		$result = $this->fileService->savePendingFiles($id, $userId, $pendingFiles, $uid);
		if (!$result->isSuccess())
		{
			return $result;
		}

		return new KnowledgeBaseInfoResult(
			uid: $uid,
			fileIds: array_merge($persistentFileIds, $pendingFiles->getFileIds()),
			fileIdsReplaces: $fileIdReplaces,
		);
	}

	private function createErrorResultByMessage(?string $message): Result
	{
		return Result::createError(new Error($message));
	}

	private function createNoteErrorResult(string $messageCode): Result
	{
		$errorCode = str_replace(
			'BIZPROC_INTERNAL_INTEGRATION_RAG_KNOWLEDGE_BASE_SERVICE_NOTE_',
			'BIZPROC_RAG_NOTE_',
			$messageCode,
		);

		return Result::createError(new Error(Loc::getMessage($messageCode), $errorCode));
	}

	private function update(
		int $id,
		string $name,
		string $description,
		int $userId,
	): \Bitrix\Main\Result
	{
		$updateDto = new UpdateKnowledgeBaseDto(
			idInDB: $id,
			description: $description,
			name: $name,
			userId: $userId,
		);
		$result = $this->validationService->validate($updateDto);
		if (!$result->isSuccess())
		{
			return $result;
		}

		try
		{
			$this->ragModuleBaseService->updateBase($updateDto);

			return new Result();
		}
		catch (SystemException $exception)
		{
			$message = Loc::getMessage('BIZPROC_INTERNAL_INTEGRATION_RAG_KNOWLEDGE_BASE_SERVICE_UPDATE_ERROR');

			return Result::createError(new Error($message, $exception->getCode()));
		}
	}

	private function delete(int $id): Result
	{
		try
		{
			$this->ragModuleBaseService->deleteBase($id);

			return new Result();
		}
		catch (SystemException $exception)
		{
			$message = Loc::getMessage('BIZPROC_INTERNAL_INTEGRATION_RAG_KNOWLEDGE_BASE_SERVICE_DELETE_ERROR');

			return Result::createError(new Error($message, $exception->getCode()));
		}
	}
}
