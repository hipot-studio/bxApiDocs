<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider\WorkflowTemplate;

use Bitrix\Bizproc\Internal\Container;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentMembershipRepository;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentMembershipRepositoryInterface;

/**
 * The predicate of using a launched AI agent copy, published beside the predicate of disposing of one.
 *
 * It says that the person takes part in the copy and nothing more. It never consults
 * {@see AiAgentProvider::canManageLaunchedTemplate()} and is never put where that predicate stands today:
 * the wizard of settings, the knowledge base of the owner and every other path of disposal stay closed to a
 * member. The only path it opens is the one a member needs for himself - his own leave.
 */
class AiAgentMembershipProvider
{
	private readonly AgentMembershipRepositoryInterface $members;

	public function __construct(?AgentMembershipRepositoryInterface $members = null)
	{
		$this->members = $members ?? Container::getAgentMembershipRepository() ?? new AgentMembershipRepository();
	}

	/**
	 * Whether the user takes part in the launched copy right now. A membership awaiting the removal of its
	 * value from the audience of the agent is no membership any more: for the person it is already over.
	 */
	public function isAgentMember(int $templateId, int $userId): bool
	{
		return $this->members->isMember($templateId, $userId);
	}
}
