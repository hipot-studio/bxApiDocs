<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Controller\Integration\Rag;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Infrastructure\Controller\Integration\AiAgent\BaseController;
use Bitrix\Bizproc\Internal\Integration\Rag\Exception\NoteUnavailableException;
use Bitrix\Bizproc\Internal\Integration\Rag\Result\KnowledgeBaseGetInfoResult;
use Bitrix\Bizproc\Internal\Integration\Rag\Result\KnowledgeBaseInfoResult;
use Bitrix\Bizproc\Internal\Integration\Rag\Result\KnowledgeBaseNoteResult;
use Bitrix\Bizproc\Internal\Integration\Rag\Service\KnowledgeBaseService;
use Bitrix\Bizproc\Internal\Integration\Rag\Service\NoteCollectionService;
use Bitrix\Bizproc\Internal\Integration\Rag\Service\RagService;
use Bitrix\Bizproc\Internal\Service\AiAgentGrid\CopyLaunchAccessService;
use Bitrix\Bizproc\Internal\Service\Feature\AiAgentsFeature;
use Bitrix\Bizproc\Public\Service\AiAgent\RegionAvailabilityServiceInterface;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter\HttpMethod;
use Bitrix\Main\Engine\JsonController;
use Bitrix\Main\Request;
use Bitrix\Rag\Internal\Enum\SectionKind;
use Bitrix\Rag\Internal\Repository\SourceRegistryRepository;
use Bitrix\Rag\Internal\Repository\SourceSectionRepository;
use CBPWorkflowTemplateUser;

/**
 * The knowledge bases of the setup panel of an AI agent. Every action takes the template the base is asked
 * about along with the uid, because a uid of a request answers for nothing by itself: the right to a base is
 * the right to the agent it belongs to.
 */
class KnowledgeBase extends JsonController
{
	public function configureActions()
	{
		return [
			'createFromNote' => [
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_POST]),
				],
			],
		];
	}

	public function createFromNoteAction(int $collectionId, int $templateId): ?array
	{
		if (!$this->isCreateFromNoteAvailable($templateId))
		{
			return null;
		}

		$currentUser = $this->currentTemplateUser();
		$userId = (int)$currentUser->getId();
		if ($userId <= 0)
		{
			$this->addError(ErrorMessage::ACCESS_DENIED->getCodedError());

			return null;
		}

		$canManageTemplate = $this->copyLaunchAccessService->canUseSetupWizard(
				$templateId,
				$userId,
				$currentUser->isAdmin(),
			);
		if (!$canManageTemplate)
		{
			$this->addError(ErrorMessage::ACCESS_DENIED->getCodedError());

			return null;
		}

		$result = $this->knowledgeBaseService->createFromNoteCollection(
				collectionId: $collectionId,
				userId: $userId,
				templateId: $templateId,
			);

		if ($result instanceof KnowledgeBaseNoteResult)
		{
			return ['uid' => $result->uid];
		}

		$this->addErrors($result->getErrors());

		return null;
	}

	private function isCreateFromNoteAvailable(int $templateId): bool
	{
		$regionAvailabilityService = ServiceLocator::getInstance()->get(
			RegionAvailabilityServiceInterface::class,
		);
		if (!$regionAvailabilityService->isAvailable())
		{
			$this->addError(
				ErrorMessage::ACCESS_DENIED->getError([], BaseController::ERROR_CODE_UNAVAILABLE_BY_REGION),
			);

			return false;
		}

		$aiAgentsFeature = ServiceLocator::getInstance()->get(AiAgentsFeature::class);
		if (!$aiAgentsFeature->isRestartAvailable($templateId))
		{
			$this->addError($aiAgentsFeature->makeUnavailableByTariffError());

			return false;
		}

		return true;
	}

	private readonly KnowledgeBaseService $knowledgeBaseService;
	private readonly CopyLaunchAccessService $copyLaunchAccessService;

	public function __construct(?Request $request = null)
	{
		parent::__construct($request);

		$this->knowledgeBaseService = ServiceLocator::getInstance()->get(KnowledgeBaseService::class);
		$this->copyLaunchAccessService = ServiceLocator::getInstance()->get(CopyLaunchAccessService::class);
	}

	public function createAction(
		string $name,
		string $description,
		array $fileIds,
		int $templateId,
	): ?array
	{
		$currentUser = $this->currentTemplateUser();

		// The base does not exist yet, so the right to the agent it is being created for is the whole answer.
		if (!$this->copyLaunchAccessService->canUseSetupWizard(
			$templateId,
			(int)$currentUser->getId(),
			$currentUser->isAdmin(),
		))
		{
			$this->addError(ErrorMessage::ACCESS_DENIED->getCodedError());

			return null;
		}

		$result = $this->knowledgeBaseService->createWithFiles(
			name: $name,
			description: $description,
			fileIds: $fileIds,
			templateId: $templateId,
			userId: (int)$currentUser->getId(),
		);

		if ($result instanceof KnowledgeBaseInfoResult)
		{
			return [
				'uid' => $result->uid,
				'fileIds' => $result->fileIds,
				'fileIdsReplaces' => $result->fileIdsReplaces,
			];
		}

		$this->addErrors($result->getErrors());

		return null;
	}

	public function getAction(string $uid, int $templateId): ?array
	{
		$currentUser = $this->currentTemplateUser();

		$result = $this->knowledgeBaseService->getInfoForUser(
			uid: $uid,
			templateId: $templateId,
			userId: (int)$currentUser->getId(),
			isUserAdmin: $currentUser->isAdmin(),
		);

		if (!$result instanceof KnowledgeBaseGetInfoResult)
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$knowledgeBaseInfo = $result->info;
		$source = null;
		$collectionId = null;
		if (ServiceLocator::getInstance()->get(RagService::class)->isSourceSyncAvailable())
		{
			$source = (new SourceRegistryRepository())->findByKnowledgeBaseId($knowledgeBaseInfo->id);
			if (($source['SOURCE_TYPE'] ?? '') === 'note-sections')
			{
				$sections = (new SourceSectionRepository())->getEntityIdsByRegistrations(
					[(int)$source['ID']],
					SectionKind::Collection,
				);
				$collectionId = $sections[(int)$source['ID']][0] ?? null;
			}
		}

		$response = [
			'uid' => $knowledgeBaseInfo->uuid,
			'name' => $knowledgeBaseInfo->name,
			'description' => $knowledgeBaseInfo->description,
			'fileIds' => $knowledgeBaseInfo->fileIds,
		];
		if (($source['SOURCE_TYPE'] ?? '') === 'note-sections')
		{
			$response['sourceType'] = 'note';
			$response['isAvailable'] = false;
			if ($collectionId !== null)
			{
				try
				{
					$collection = (new NoteCollectionService())->getAvailableCollection($collectionId);
					if ($collection !== null)
					{
						$response['name'] = $collection->name;
						$response['description'] = $collection->description;
						$response['isAvailable'] = true;
						$response['collection'] = [
							'id' => $collectionId,
							'title' => $collection->name,
						];
					}
				}
				catch (NoteUnavailableException)
				{
					// Keep the knowledge base visible so its uid is preserved while Note is unavailable.
				}
			}
		}

		return $response;
	}

	public function updateAction(
		string $uid,
		int $templateId,
		string $name,
		string $description,
		array $fileIds,
	): ?array
	{
		$currentUser = $this->currentTemplateUser();

		$result = $this->knowledgeBaseService->updateWithFiles(
			uid: $uid,
			templateId: $templateId,
			name: $name,
			description: $description,
			fileIds: $fileIds,
			userId: (int)$currentUser->getId(),
			isUserAdmin: $currentUser->isAdmin(),
		);

		if ($result instanceof KnowledgeBaseInfoResult)
		{
			return [
				'uid' => $result->uid,
				'fileIds' => $result->fileIds,
				'fileIdsReplaces' => $result->fileIdsReplaces,
			];
		}

		$this->addErrors($result->getErrors());

		return null;
	}

	/**
	 * The acting user, taken from the state of the server rather than from the request, the way the actions of
	 * the AI-agent section take it
	 * ({@see \Bitrix\Bizproc\Infrastructure\Controller\Integration\AiAgent\Template}).
	 */
	private function currentTemplateUser(): CBPWorkflowTemplateUser
	{
		return new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser);
	}
}
