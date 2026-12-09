<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\Approval;

/**
 * What a decision of a performer of an approval task turned out to be.
 */
enum AutoDecisionResolution
{
	/** Taken by the automation for a performer who still waited: the answer gets the mark of the automation. */
	case Automatic;

	/** Taken by the person, or by anybody outside the area of the automation. */
	case Manual;

	/** Came after another decision of the same performer and must change nothing. */
	case Discard;
}
