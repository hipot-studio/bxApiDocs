<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TaskSuggestion;

use Bitrix\Main\Web\Json;

/**
 * Similarity hash: tasks of one template that expect the same decision share it. Both the grid of the
 * processes and the lookup of the compatible tasks read the formula here, so the grouping the user sees
 * and the set the server offers can never disagree.
 *
 * A pure function of what it is given: it reads no database and knows nothing of the queue, and the
 * template is named separately because its two callers take it from different places.
 *
 * The copy of the formula in bizprocmobile stays its own on purpose - the modules are updated
 * independently, and code shared between them caused BUGS #256927.
 */
final class TaskSimilarityHasher
{
	public static function hash(array $task, int $templateId): string
	{
		$hashData = ['TEMPLATE_ID' => $templateId];

		if (isset($task['ACTIVITY_NAME']))
		{
			$hashData['ACTIVITY_NAME'] = $task['ACTIVITY_NAME'];
		}

		if (isset($task['ACTIVITY']) && $task['ACTIVITY'] === 'HandleExternalEventActivity')
		{
			$hashData['TASK_ID'] = $task['ID'];
		}

		$parameters = $task['PARAMETERS'] ?? null;

		if (is_array($parameters))
		{
			if (isset($parameters['ShowComment']))
			{
				$hashData['ShowComment'] = $parameters['ShowComment'];
			}

			if (isset($parameters['REQUEST']))
			{
				$hashData['REQUEST'] = $parameters['REQUEST'];
				if (is_array($parameters['REQUEST']))
				{
					foreach ($parameters['REQUEST'] as $property)
					{
						// a template built outside the designer may hold a REQUEST element of any shape
						$propertyType = (is_array($property) || $property instanceof \ArrayAccess)
							? ($property['Type'] ?? null)
							: null
						;
						if ($propertyType === 'file' || $propertyType === 'S:DiskFile')
						{
							$hashData['TASK_ID'] = $task['ID'];

							break;
						}
					}
				}
			}
		}

		return md5(Json::encode($hashData));
	}
}
