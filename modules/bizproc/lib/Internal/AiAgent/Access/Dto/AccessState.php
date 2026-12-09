<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\AiAgent\Access\Dto;

use Bitrix\Bizproc\Internal\Model\AiAgent\AgentAccessRequestTable;

/**
 * The state of access to a launched AI agent copy, as the row of the list shows it.
 *
 * One vocabulary for the three places that speak it: the batch pass of the list, the control of the row and
 * the actions of the controller. A state is about using the agent and never about disposing of it. The
 * resolver below belongs here for the same reason the vocabulary does - the three places must answer one
 * state for one row, and the answer of the leave is the state the row goes to.
 */
enum AccessState: string
{
	/**
	 * Nothing to ask and nothing to leave: an own copy, a template that was never started, a system row or
	 * an agent without an addressable audience. The last case shows no button at all rather than a refusal:
	 * promising what cannot be delivered is worse than staying silent.
	 */
	case None = 'none';

	/** A foreign launched copy with an audience, free of a request of this user. */
	case Requestable = 'requestable';

	/** The request waits for the decision of the owner. */
	case Requested = 'requested';

	/**
	 * The last request of this user was refused. A state of its own: without it the row would keep inviting
	 * a person whose request has already been turned down, and a repeated request is an explicit action.
	 */
	case Declined = 'declined';

	/** The user takes part in the copy; this very state carries the leave. */
	case Joined = 'joined';

	/**
	 * The state of one row for one user, in the order of priority.
	 *
	 * Membership comes first and outweighs the audience: an owner who took the multiple user constants out
	 * of the settings would otherwise lock the member in the composition, because the row of the list is
	 * the only surface a member has - the wizard of settings is closed to him. For everybody else the
	 * audience decides: an agent with nothing to address shows no button at all rather than a refusal.
	 *
	 * @param bool $isForeignLaunchedCopy a started copy of somebody else, the only kind of row with a state
	 * @param bool $hasAudience whether the copy carries a constant a member can be written into
	 * @param string|null $requestStatus status of the request of this user over this copy, if there is one
	 */
	public static function resolve(
		bool $isForeignLaunchedCopy,
		bool $hasAudience,
		bool $isMember,
		?string $requestStatus,
	): self
	{
		if (!$isForeignLaunchedCopy)
		{
			return self::None;
		}

		if ($isMember)
		{
			return self::Joined;
		}

		if (!$hasAudience)
		{
			return self::None;
		}

		return match ($requestStatus) {
			AgentAccessRequestTable::STATUS_PENDING => self::Requested,
			AgentAccessRequestTable::STATUS_DECLINED => self::Declined,
			// An accepted request without a membership means the membership is already over, and a closed
			// one releases the pair: both let the user ask again.
			default => self::Requestable,
		};
	}
}
