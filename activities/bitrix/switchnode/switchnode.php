<?php

declare(strict_types=1);

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Public\Activity\BaseComplexActivity;

class CBPSwitchNode extends BaseComplexActivity
{
	private array $remainingActivityNames = [];

	protected function getStartActivityNames(): array
	{
		$this->outputPortId = -1;
		$this->remainingActivityNames = parent::getStartActivityNames();

		return $this->getNextActivityNames();
	}

	protected function onDeadEndReached(CBPActivity $lastActivity): array
	{
		$outputNames = $this->getRawProperty(static::OUTPUT_ACTIVITY_NAMES);
		$nameWithPort = static::createOutputName($lastActivity->getName(), $lastActivity->getOutputPortId());
		if (isset($outputNames[$nameWithPort]))
		{
			$this->outputPortId = (int)$outputNames[$nameWithPort];
			$this->remainingActivityNames = [];

			return [];
		}

		return $this->getNextActivityNames();
	}

	private function getNextActivityNames(): array
	{
		$name = array_shift($this->remainingActivityNames);

		return $name === null ? [] : [$name];
	}
}
