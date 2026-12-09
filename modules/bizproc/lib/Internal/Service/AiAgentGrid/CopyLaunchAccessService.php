<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AiAgentGrid;

use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\AiAgentRepository;
use Bitrix\Bizproc\Public\Provider\WorkflowTemplate\AiAgentProvider;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;

final class CopyLaunchAccessService
{
	public function __construct(
		private readonly AiAgentRepository $aiAgentRepository,
		private readonly AiAgentProvider $aiAgentProvider,
		private readonly TemplateAccessService $templateAccessService,
	) {}

	public function resolveOriginalIds(array $copyIds): array
	{
		$copyIds = $this->positiveIds($copyIds);
		if (!$copyIds)
		{
			return [];
		}

		$settings = $this->aiAgentRepository->getOriginSettings($copyIds);

		$systemCodes = [];
		foreach ($settings as $copySettings)
		{
			$code = $copySettings['code'] ?? null;
			if (is_string($code) && $code !== '')
			{
				$systemCodes[$code] = $code;
			}
		}
		$systemTemplateIds = $systemCodes
			? $this->aiAgentRepository->findSystemTemplateIdsByCodes(array_values($systemCodes))
			: []
		;

		$candidateIds = [];
		foreach ($copyIds as $copyId)
		{
			$code = $settings[$copyId]['code'] ?? null;
			$candidateIds[$copyId] = is_string($code) && $code !== ''
				? ($systemTemplateIds[$code] ?? null)
				: ($settings[$copyId]['originTemplateId'] ?? null)
			;
		}

		$originalIds = array_flip($this->aiAgentRepository->filterAiAgentOriginalIds(
			array_values(array_filter($candidateIds)),
		));

		$resolved = [];
		foreach ($candidateIds as $copyId => $candidateId)
		{
			$resolved[$copyId] = $candidateId !== null && isset($originalIds[$candidateId]) ? $candidateId : null;
		}

		return $resolved;
	}

	public function canRestartBatch(array $copyIds, ?int $userId = null): array
	{
		$copyIds = $this->positiveIds($copyIds);
		if (!$copyIds)
		{
			return [];
		}

		if ($this->templateAccessService->hasAiAgentLaunchAllScope($userId))
		{
			return array_fill_keys($copyIds, true);
		}

		$originalIds = $this->resolveOriginalIds($copyIds);
		$rights = $this->templateAccessService->canLaunchAiAgentBatch(
			array_values(array_unique(array_filter($originalIds))),
			$userId,
		);

		$verdicts = [];
		foreach ($copyIds as $copyId)
		{
			$originalId = $originalIds[$copyId] ?? null;
			$verdicts[$copyId] = $originalId !== null && ($rights[$originalId] ?? false);
		}

		return $verdicts;
	}

	public function canRestart(int $copyId, ?int $userId = null): bool
	{
		return $this->canRestartBatch([$copyId], $userId)[$copyId] ?? false;
	}

	public function canUseSetupWizard(int $copyId, int $userId, bool $isUserAdmin): bool
	{
		if ($copyId <= 0 || $userId <= 0)
		{
			return false;
		}

		if ($this->aiAgentRepository->isScenarioTemplate($copyId))
		{
			return $this->aiAgentProvider->canManageLaunchedTemplate($copyId, $userId, $isUserAdmin);
		}

		if ($this->aiAgentRepository->isLaunchPending($copyId))
		{
			$isWizardOfUser = $this->aiAgentProvider->canManageLaunchedTemplate($copyId, $userId, $isUserAdmin);
		}
		else
		{
			$isWizardOfUser = $this->aiAgentProvider->isRestartableLaunchedTemplate($copyId);
		}

		return $isWizardOfUser && ($isUserAdmin || $this->canRestart($copyId, $userId));
	}

	private function positiveIds(array $ids): array
	{
		return array_values(array_unique(array_filter(
			array_map('intval', $ids),
			static fn(int $id): bool => $id > 0,
		)));
	}
}
