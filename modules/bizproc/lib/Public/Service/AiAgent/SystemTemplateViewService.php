<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\AiAgent;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Internal\Grid\AiAgents\Visibility\HiddenAiAgentsRegistry;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\AiAgentRepository;
use Bitrix\Bizproc\Internal\Service\Feature\AiAgentsFeature;
use Bitrix\Bizproc\Internal\Service\Feature\BaseFeature;
use Bitrix\Bizproc\Public\Feature\AiAgent\SystemTemplateViewFlag;
use Bitrix\Bizproc\Public\Provider\WorkflowTemplate\AiAgentProvider;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Result;
use CBPWorkflowTemplateUser;

/**
 * The single predicate "this user may look at the system AI-agent template behind this grid row", shared
 * by the grid action, the editor page and the read actions of the designer, so the surfaces of the view
 * cannot drift apart. Mirror of {@see \Bitrix\Bizproc\Internal\Service\AiAgentGrid\LaunchableTemplateResolver}
 * on the reading side.
 *
 * A row of the grid is either a system template of the catalogue or a copy launched from one; both are
 * answered with the id of the system template, which is the only row the view ever reads. The write paths
 * of the designer resolve a template by SYSTEM_CODE IS NULL and this one by SYSTEM_CODE IS NOT NULL, so
 * the two sets do not meet and the view opens no path to a write.
 *
 * The rights are a capability and not a permission on the row: a system template has no author and no
 * scope names it, so whoever edits workflow templates at all may look at it
 * {@see TemplateAccessService::canEditTemplates()}. A launched copy is somebody's, so it additionally
 * asks the ownership guard of the section.
 *
 * The rollout flag {@see SystemTemplateViewFlag} is read here and nowhere else: while it is off every surface
 * of the view is refused the same way as a user without the right.
 */
final class SystemTemplateViewService
{
	/** Result data key carrying the id of the system template the row resolves to. */
	public const SYSTEM_TEMPLATE_ID = 'systemTemplateId';

	/** Result data key carrying the system code of that template. */
	public const SYSTEM_CODE = 'systemCode';

	/**
	 * The only error code the predicate emits. A row of another kind, a hidden agent, a copy whose system
	 * template is gone and a user without the right are deliberately indistinguishable: telling them apart
	 * would turn any consumer into an oracle over template ids and would leak the system code of a hidden
	 * agent.
	 */
	public const ERROR_CODE_ACCESS_DENIED = 'accessDenied';

	/**
	 * Answers of {@see self::warmupViewRights()}, per user: the grid asks canView() once per row.
	 *
	 * @var array<string, array<int, bool>>
	 */
	private array $warmViewRights = [];

	/**
	 * $aiAgentsFeature is declared by the base gate so that a caller may hand in another instance;
	 * {@see AiAgentsFeature} is final and would otherwise admit no substitute at all.
	 */
	public function __construct(
		private readonly AiAgentRepository $aiAgentRepository,
		private readonly HiddenAiAgentsRegistry $hiddenAiAgents,
		private readonly TemplateAccessService $templateAccessService,
		private readonly AiAgentProvider $aiAgentProvider,
		private readonly RegionAvailabilityServiceInterface $regionAvailabilityService,
		private readonly BaseFeature $aiAgentsFeature = new AiAgentsFeature(),
	) {}

	public function canView(int $rowTemplateId, ?int $userId = null): bool
	{
		return $this->warmViewRights[$this->userKey($userId)][$rowTemplateId]
			?? $this->resolve($rowTemplateId, $userId)->isSuccess()
		;
	}

	/**
	 * Answers canView() for a whole page of the grid in a fixed number of queries, the same way resolve()
	 * answers a single row.
	 *
	 * @param array<int, int> $rowTemplateIds
	 */
	public function warmupViewRights(array $rowTemplateIds, ?int $userId = null): void
	{
		$userKey = $this->userKey($userId);
		$rowTemplateIds = array_values(array_unique(array_filter(
			array_map('intval', $rowTemplateIds),
			fn(int $id) => $id > 0 && !isset($this->warmViewRights[$userKey][$id]),
		)));
		if (!$rowTemplateIds)
		{
			return;
		}

		$rights = array_fill_keys($rowTemplateIds, false);
		if ($this->isViewOpenTo($userId))
		{
			$rights = $this->resolveRights($rowTemplateIds, $userId) + $rights;
		}

		$this->warmViewRights[$userKey] = $rights + ($this->warmViewRights[$userKey] ?? []);
	}

	/**
	 * @param int $rowTemplateId Id of the grid row: a system template or a copy launched from one.
	 * @param int|null $userId Null resolves the current user, never someone else's or an anonymous one.
	 *
	 * @return Result Successful result carries SYSTEM_TEMPLATE_ID and SYSTEM_CODE. On failure it carries
	 *   a single accessDenied error and no data.
	 */
	public function resolve(int $rowTemplateId, ?int $userId = null): Result
	{
		if ($rowTemplateId <= 0)
		{
			return $this->denyAccess();
		}

		if (!$this->isViewOpenTo($userId))
		{
			return $this->denyAccess();
		}

		$systemCode = $this->aiAgentRepository->getSystemAiAgentCode($rowTemplateId);
		$isLaunchedCopy = $systemCode === null;
		if ($isLaunchedCopy)
		{
			$systemCode = $this->aiAgentRepository->getOriginSystemCode($rowTemplateId);
		}

		if ($systemCode === null)
		{
			return $this->denyAccess();
		}

		$systemTemplateId = $this->aiAgentRepository->findSystemTemplateIdByCode($systemCode);
		// For the row that carries the code itself the lookup is what confirms its section: the weaker
		// getSystemAiAgentCode() above knows the type and the code, but not where the template lives.
		if ($systemTemplateId === null || (!$isLaunchedCopy && $systemTemplateId !== $rowTemplateId))
		{
			return $this->denyAccess();
		}

		if (in_array($systemCode, $this->hiddenAiAgents->getHiddenSystemCodes(), true))
		{
			return $this->denyAccess();
		}

		if ($isLaunchedCopy &&!$this->canManageCopy($rowTemplateId, $userId))
		{
			return $this->denyAccess();
		}

		return (new Result())->setData([
			self::SYSTEM_TEMPLATE_ID => $systemTemplateId,
			self::SYSTEM_CODE => $systemCode,
		]);
	}

	/** The gates that do not depend on the row. */
	private function isViewOpenTo(?int $userId): bool
	{
		return Feature::isEnabled(SystemTemplateViewFlag::class)
			&& $this->regionAvailabilityService->isAvailable()
			&& $this->aiAgentsFeature->isAvailable()
			&& $this->templateAccessService->canEditTemplates($userId)
		;
	}

	/**
	 * The row branches of resolve() for many rows at once.
	 *
	 * @param list<int> $rowTemplateIds
	 *
	 * @return array<int, bool>
	 */
	private function resolveRights(array $rowTemplateIds, ?int $userId): array
	{
		$systemCodes = $this->aiAgentRepository->getSystemAiAgentCodes($rowTemplateIds);
		$copyIds = array_values(array_diff($rowTemplateIds, array_keys($systemCodes)));
		$originCodes = array_filter(array_map(
			static fn(array $settings) => $settings['code'] ?? null,
			$this->aiAgentRepository->getOriginSettings($copyIds),
		));

		$systemTemplateIds = $this->aiAgentRepository->findSystemTemplateIdsByCodes(
			array_values(array_unique([...array_values($systemCodes), ...array_values($originCodes)])),
		);
		$hiddenCodes = $this->hiddenAiAgents->getHiddenSystemCodes();
		$isOpenCode = static fn(string $code) => isset($systemTemplateIds[$code])
			&& !in_array($code, $hiddenCodes, true)
		;

		$rights = [];
		foreach ($systemCodes as $templateId => $systemCode)
		{
			$systemCode = (string)$systemCode;
			$rights[(int)$templateId] = $isOpenCode($systemCode) && $systemTemplateIds[$systemCode] === (int)$templateId;
		}

		$candidateCopyIds = array_keys(array_filter($originCodes, static fn($code) => $isOpenCode((string)$code)));
		$user = new CBPWorkflowTemplateUser($userId ?? CBPWorkflowTemplateUser::CurrentUser);
		$manageableCopyIds = $this->aiAgentProvider->filterManageableLaunchedTemplates(
			$candidateCopyIds,
			(int)$user->getId(),
			$user->isAdmin(),
		);
		foreach ($manageableCopyIds as $copyId)
		{
			$rights[$copyId] = true;
		}

		return $rights;
	}

	private function userKey(?int $userId): string
	{
		return $userId === null ? 'current' : (string)$userId;
	}

	/**
	 * A copy belongs to whoever launched it, so the view of it is the same ownership guard the section
	 * already uses for managing an agent - the capability alone does not open somebody else's copy.
	 */
	private function canManageCopy(int $templateId, ?int $userId): bool
	{
		$user = new CBPWorkflowTemplateUser($userId ?? CBPWorkflowTemplateUser::CurrentUser);

		return $this->aiAgentProvider->canManageLaunchedTemplate(
			$templateId,
			(int)$user->getId(),
			$user->isAdmin(),
		);
	}

	private function denyAccess(): Result
	{
		$result = new Result();
		$result->addError(ErrorMessage::ACCESS_DENIED->getError([], self::ERROR_CODE_ACCESS_DENIED));

		return $result;
	}
}
