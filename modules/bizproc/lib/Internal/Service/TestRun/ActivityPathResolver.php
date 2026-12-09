<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TestRun;

use Bitrix\Bizproc\Internal\Service\TestRun\Dto\ActivityDecision;

final class ActivityPathResolver
{
	public function resolve(\CBPActivity $activity): array
	{
		$path = [];
		$current = $activity;
		while ($current !== null)
		{
			array_unshift($path, $current->getName());
			$current = $current->parent;
		}

		if (count($path) > 1)
		{
			array_shift($path);
		}

		return $path;
	}

	public function keyForActivity(\CBPActivity $activity): string
	{
		return ActivityDecision::key($this->resolve($activity));
	}
}
