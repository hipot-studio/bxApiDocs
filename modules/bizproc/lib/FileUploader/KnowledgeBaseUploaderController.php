<?php
declare(strict_types=1);

namespace Bitrix\Bizproc\FileUploader;

use Bitrix\Bizproc\Internal\Integration\Rag\Result\KnowledgeBaseGetInfoResult;
use Bitrix\Bizproc\Internal\Integration\Rag\Service\KnowledgeBaseAccessService;
use Bitrix\Bizproc\Internal\Integration\Rag\Service\KnowledgeBaseService;
use Bitrix\Bizproc\Internal\Integration\Rag\Service\RagService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\UI\FileUploader\UploadRequest;
use Bitrix\UI\FileUploader\CanUploadResult;
use Bitrix\UI\FileUploader\FileOwnershipCollection;
use Bitrix\UI\FileUploader\Configuration;
use Bitrix\UI\FileUploader\UploaderController;

class KnowledgeBaseUploaderController extends UploaderController
{
	public const OPTION_KNOWLEDGE_BASE_UID = 'knowledgeBaseUid';

	/**
	 * The agent the base of the request belongs to. Both options come from the client and neither is
	 * trusted: the pair is only what the rights are asked about, never what they are derived from.
	 */
	public const OPTION_TEMPLATE_ID = 'templateId';

	private ?bool $canManageKnowledgeBase = null;

	private bool $isKnowledgeBaseInfoRead = false;

	private ?KnowledgeBaseGetInfoResult $knowledgeBaseInfo = null;

	public function __construct(array $options = [])
	{
		$options[self::OPTION_KNOWLEDGE_BASE_UID] = (string)($options[self::OPTION_KNOWLEDGE_BASE_UID] ?? '');
		$options[self::OPTION_TEMPLATE_ID] = (int)($options[self::OPTION_TEMPLATE_ID] ?? 0);

		parent::__construct($options);
	}

	public function isAvailable(): bool
	{

		return CurrentUser::get()->getId() > 0
			&& ServiceLocator::getInstance()->get(RagService::class)->isAvailable()
		;
	}

	public function getConfiguration(): Configuration
	{
		$ragService = ServiceLocator::getInstance()
			->get(RagService::class)
		;

		return (new Configuration())
			->setAcceptedFileTypes($ragService->getAcceptedFileTypes())
			->setMaxFileSize($ragService->getMaxFileSize())
		;
	}

	public function canUpload(?UploadRequest $uploadRequest = null): CanUploadResult|bool
	{
		return $this->isAvailable() && $this->canManageKnowledgeBase();
	}

	public function canView(): bool
	{
		return $this->isAvailable() && $this->canManageKnowledgeBase();
	}

	public function verifyFileOwner(FileOwnershipCollection $files): void
	{
		$ownFileIds = $this->getKnowledgeBasePersistentFilesIds();
		foreach ($files as $file)
		{
			$file->markAsOwn(in_array($file->getId(), $ownFileIds, true));
		}
	}

	public function canRemove(): bool
	{
		return false;
	}

	/**
	 * @return array<int>
	 */
	public function getKnowledgeBasePersistentFilesIds(): array
	{
		if (!$this->canManageKnowledgeBase())
		{
			return [];
		}

		return $this->getKnowledgeBaseInfo()?->info->fileIds ?? [];
	}

	public function getOptionKnowledgeBaseId(): string
	{
		return (string)$this->getOption(self::OPTION_KNOWLEDGE_BASE_UID);
	}

	public function getOptionTemplateId(): int
	{
		return (int)$this->getOption(self::OPTION_TEMPLATE_ID);
	}

	/**
	 * Whether the current user may read and change the base named by the options. An empty uid is a base
	 * that does not exist yet - the upload of a new base has nothing of anybody else to reach through it,
	 * and the base it ends up in is bound to a template only when it is created.
	 */
	private function canManageKnowledgeBase(): bool
	{
		return $this->canManageKnowledgeBase ??= $this->resolveKnowledgeBaseAccess();
	}

	private function resolveKnowledgeBaseAccess(): bool
	{
		if ($this->getOptionKnowledgeBaseId() === '')
		{
			return true;
		}

		$infoResult = $this->getKnowledgeBaseInfo();
		if ($infoResult === null)
		{
			return false;
		}

		$currentUser = new \CBPWorkflowTemplateUser(\CBPWorkflowTemplateUser::CurrentUser);

		return ServiceLocator::getInstance()
			->get(KnowledgeBaseAccessService::class)
			->canManageInfo(
				$infoResult->info,
				$this->getOptionTemplateId(),
				(int)$currentUser->getId(),
				$currentUser->isAdmin(),
			)
		;
	}

	/** The base of the options, read once: both the rights and the files of the base come off it. */
	private function getKnowledgeBaseInfo(): ?KnowledgeBaseGetInfoResult
	{
		if ($this->isKnowledgeBaseInfoRead)
		{
			return $this->knowledgeBaseInfo;
		}

		$this->isKnowledgeBaseInfoRead = true;

		$knowledgeBaseUid = $this->getOptionKnowledgeBaseId();
		if ($knowledgeBaseUid === '')
		{
			return null;
		}

		$result = ServiceLocator::getInstance()
			->get(KnowledgeBaseService::class)
			->getInfo($knowledgeBaseUid)
		;

		$this->knowledgeBaseInfo = $result instanceof KnowledgeBaseGetInfoResult ? $result : null;

		return $this->knowledgeBaseInfo;
	}
}
