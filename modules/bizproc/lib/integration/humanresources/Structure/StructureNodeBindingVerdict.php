<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\HumanResources\Structure;

/**
 * Why the node binding of an employee trigger took the employee of the event, or why it did not. The cases
 * mirror the verdicts of humanresources by name; the refusal code of each belongs to the trigger.
 */
enum StructureNodeBindingVerdict
{
	case Applicable;
	case NoEmployee;
	case UnresolvedFilter;
	case StaleUserCodes;
	case NoStructureCodes;
	case NoMemberNodes;
	case OutsideSelection;
}
