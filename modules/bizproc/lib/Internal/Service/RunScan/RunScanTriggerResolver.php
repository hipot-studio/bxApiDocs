<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan;

use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanConditions;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanSource;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEventKind;

/**
 * Tells the scanner nodes by the type of a trigger and gives their conditions, sources and kinds of event.
 *
 * A scanner node is the class CBP<Type> implementing {@see RunScanTrigger}: a class already declared is taken as
 * it is, otherwise the activity file of the type is included.
 */
final class RunScanTriggerResolver
{
	private const ACTIVITY_CLASS_PREFIX = 'CBP';

	/** @var array<string, class-string<RunScanTrigger>> */
	private array $triggerClasses = [];

	public function isScanTrigger(string $triggerType): bool
	{
		return $this->getTriggerClass($triggerType) !== null;
	}

	/**
	 * @return RunScanConditions|null null - not a scanner node, or a node whose conditions cannot be read
	 */
	public function getConditions(string $triggerType, array $applyRules): ?RunScanConditions
	{
		$triggerClass = $this->getTriggerClass($triggerType);

		return $triggerClass === null ? null : $triggerClass::getRunScanConditions($applyRules);
	}

	/**
	 * The kind of event the node names itself: the base gives the subscriptions of a kind, not of a type.
	 *
	 * @return ProcessControlEventKind|null null - not a scanner node
	 */
	public function getEventKind(string $triggerType): ?ProcessControlEventKind
	{
		$triggerClass = $this->getTriggerClass($triggerType);

		return $triggerClass === null ? null : $triggerClass::getEventKind();
	}

	/**
	 * @return RunScanSource|null null - not a scanner node, or its source is not there
	 */
	public function getSource(string $triggerType): ?RunScanSource
	{
		$triggerClass = $this->getTriggerClass($triggerType);
		$sourceClass = $triggerClass === null ? null : $triggerClass::getRunScanSourceClass();

		if ($sourceClass === null || !class_exists($sourceClass) || !is_subclass_of($sourceClass, RunScanSource::class))
		{
			return null;
		}

		return new $sourceClass();
	}

	/**
	 * Only a found class is kept: a class declared later, the way a test declares its node, is found then.
	 *
	 * @return class-string<RunScanTrigger>|null
	 */
	private function getTriggerClass(string $triggerType): ?string
	{
		if (isset($this->triggerClasses[$triggerType]))
		{
			return $this->triggerClasses[$triggerType];
		}

		if (preg_match('/^\w+$/', $triggerType) !== 1)
		{
			return null;
		}

		$class = self::ACTIVITY_CLASS_PREFIX . $triggerType;
		if (!class_exists($class, false))
		{
			\CBPRuntime::getRuntime()->includeActivityFile($triggerType);
		}

		if (!class_exists($class, false) || !is_subclass_of($class, RunScanTrigger::class))
		{
			return null;
		}

		$this->triggerClasses[$triggerType] = $class;

		return $class;
	}
}
