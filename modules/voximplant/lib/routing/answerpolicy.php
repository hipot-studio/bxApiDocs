<?php

namespace Bitrix\Voximplant\Routing;

use Bitrix\Voximplant\Model\CallTable;
use Bitrix\Voximplant\Model\CallUserTable;

/**
 * Decides whether an operator may answer an incoming call or report readiness, and which status
 * the call gets back after its pending invitations are withdrawn. Pure functions, no storage access.
 */
final class AnswerPolicy
{
	public const ERROR_REASSIGNED = 'CALL_REASSIGNED';
	public const ERROR_WRONG_STATE = 'ERROR_WRONG_STATE';

	/**
	 * Checks the "answer" press of the operator.
	 *
	 * @param string $callStatus Status of the call.
	 * @param string|null $userStatus Status of the operator in the call, null if the operator is not invited.
	 * @return string|null Error code or null if the answer is allowed.
	 */
	public static function checkAnswer(string $callStatus, ?string $userStatus): ?string
	{
		if ($callStatus !== CallTable::STATUS_WAITING)
		{
			return self::ERROR_WRONG_STATE;
		}

		if ($userStatus !== CallUserTable::STATUS_INVITING)
		{
			return self::ERROR_REASSIGNED;
		}

		return null;
	}

	/**
	 * Checks the readiness report of the operator, sent when the client SDK is ready to receive the call.
	 *
	 * @param string $callStatus Status of the call.
	 * @param string|null $userStatus Status of the operator in the call, null if the operator is not invited.
	 * @return string|null Error code or null if the call may be connected to the operator.
	 */
	public static function checkReady(string $callStatus, ?string $userStatus): ?string
	{
		$isCallPending = in_array($callStatus, [CallTable::STATUS_WAITING, CallTable::STATUS_CONNECTING], true);
		$isUserPending = in_array(
			$userStatus,
			[CallUserTable::STATUS_INVITING, CallUserTable::STATUS_CONNECTING],
			true
		);

		return ($isCallPending && $isUserPending) ? null : self::ERROR_REASSIGNED;
	}

	/**
	 * Returns the call status to set after all pending invitations are removed.
	 *
	 * @param string $callStatus Current status of the call.
	 * @return string|null New status or null if the status must stay as is.
	 */
	public static function statusAfterInvitesRemoved(string $callStatus): ?string
	{
		return $callStatus === CallTable::STATUS_CONNECTING ? CallTable::STATUS_WAITING : null;
	}
}
