<?php

declare(strict_types=1);

namespace Bitrix\TasksMobile\Filter;

use Bitrix\Mobile;

/**
 * Task-side descriptor normalizer: the shared rules live in the core, only the selectors
 * of the task lists (tasks Helper\Filter and socialnetwork V2 FilterDataProvider) are named here.
 */
final class FieldDescriptorNormalizer extends Mobile\Filter\FieldDescriptorNormalizer
{
	protected function getEntityMap(): array
	{
		return [
			'user' => 'user',
			'project' => 'project',
			'task-tag' => 'task-tag',
			'flow' => 'task-flow',
		];
	}
}
