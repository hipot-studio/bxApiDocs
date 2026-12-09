<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Trigger\ProcessControl;

use Bitrix\Bizproc\Activity\ActivityDescription;
use Bitrix\Bizproc\Activity\Enum\ActivityGroup;
use Bitrix\Bizproc\Activity\Enum\ActivityType;
use Bitrix\Bizproc\Public\Feature\Node\ProcessControlNodesFlag;
use Bitrix\Main\Config\Feature;

/**
 * What every process control node declares the same way in its .description.php: a trigger of the group
 * «Управление процессом», out of the catalog while the flag is off, returning the common fields before its own.
 */
final class ProcessControlTriggerDescription
{
	/**
	 * The given description is changed in place; a description without the type of a trigger is returned as a copy
	 * with that type added, the type of a description being fixed.
	 *
	 * @param string $triggerClass the class of the node: whether it has a run
	 *     ({@see BaseProcessControlTrigger::hasRunFields()}) and its own fields (getOwnReturn()) are read from it;
	 *     a class that is not a node of the foundation gets the common fields with the fields of the run
	 */
	public static function apply(ActivityDescription $description, string $triggerClass): ActivityDescription
	{
		$isNode = is_subclass_of($triggerClass, BaseProcessControlTrigger::class);
		$withRunFields = !$isNode || $triggerClass::hasRunFields();
		$ownReturn = $isNode && method_exists($triggerClass, 'getOwnReturn') ? $triggerClass::getOwnReturn() : [];

		$description
			->setGroups([ActivityGroup::PROCESS_CONTROL->value])
			->setExcluded(!Feature::isEnabled(ProcessControlNodesFlag::class))
			->setReturn([...BaseProcessControlTrigger::getCommonReturn($withRunFields), ...$ownReturn])
		;

		if (!in_array(ActivityType::TRIGGER->value, $description->getType(), true))
		{
			$data = $description->toArray();
			$data['TYPE'] = [...$description->getType(), ActivityType::TRIGGER->value];
			$description = ActivityDescription::makeFromArray($data);
		}

		return $description;
	}
}
