<?php

namespace Bitrix\Sign\Type\HandOut;

/**
 * Why a position of a hand-out operation did not reach its snapshot. The reason is stored as a code
 * and the text of it is chosen at the moment of the showing, so a wording changed later does not
 * have to be migrated over the stored positions.
 *
 * The names are the normative ones of ALG-01: IncompleteProfile is INCOMPLETE_PROFILE (ERR-001),
 * UserInactive is USER_INACTIVE (ERR-002), BuildFailed is BUILD_FAILED (ERR-005). Those three belong
 * to the step of one position; Expired belongs to the queue itself and is written into the positions
 * still waiting in an operation whose term has run out, so that a closed position always carries a code
 * to show the initiator.
 */
enum FailureReason: string
{
	case IncompleteProfile = 'incomplete_profile';
	case UserInactive = 'user_inactive';
	case BuildFailed = 'build_failed';
	case Expired = 'expired';
}
