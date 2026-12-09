<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Integration\Rag\Service;

use Bitrix\Bizproc\Internal\Integration\Rag\Repository\KnowledgeBaseTemplateBindingRepository;
use Bitrix\Bizproc\Internal\Service\AiAgentGrid\CopyLaunchAccessService;
use Bitrix\Rag\Public\Dto\KnowledgeBaseInfoDto;

/**
 * Who may read and change a knowledge base. There is no model of rights of its own: a base belongs to the AI
 * agent it was created for, so both halves are required - the right to manage that agent and the server-side
 * binding of the base to it. Owning an agent says nothing about a base it was never bound to, and holding a
 * uid says nothing about the agent.
 */
final class KnowledgeBaseAccessService
{
	public function __construct(
		private readonly KnowledgeBaseTemplateBindingRepository $bindingRepository,
		private readonly CopyLaunchAccessService $copyLaunchAccessService,
	) {}

	/**
	 * @param int $baseAuthorUserId AUTHOR_USER_ID of the base, asked for by the transitional rule alone
	 */
	public function canManage(
		string $uid,
		int $templateId,
		int $baseAuthorUserId,
		int $userId,
		bool $isUserAdmin,
	): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		if ($isUserAdmin)
		{
			return true;
		}

		if (!$this->copyLaunchAccessService->canUseSetupWizard($templateId, $userId, isUserAdmin: false))
		{
			return false;
		}

		if ($this->bindingRepository->isBound($uid, $templateId))
		{
			return true;
		}

		// bases older than the binding {@see KnowledgeBaseTemplateBindingRepository::isLegacyBound()}
		return $this->bindingRepository->isLegacyBound($uid, $templateId, $baseAuthorUserId);
	}

	public function canManageInfo(
		KnowledgeBaseInfoDto $info,
		int $templateId,
		int $userId,
		bool $isUserAdmin,
	): bool
	{
		return $this->canManage($info->uuid, $templateId, $info->authorUserId, $userId, $isUserAdmin);
	}
}
