<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\Contract;

use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEventKind;

/**
 * A scanner node: a trigger whose firings the run scanner finds instead of an event. The scanner reads the class
 * of the node (CBP<Type>) without creating it, so the methods are static. The own conditions of the node must be
 * a part of its rules (APPLY_RULES): the count of a subscription restarts when they change.
 */
interface RunScanTrigger
{
	/**
	 * @return class-string<RunScanSource>
	 */
	public static function getRunScanSourceClass(): string;

	/**
	 * Builds the conditions of the node from its published rules.
	 */
	public static function getRunScanConditions(array $applyRules): RunScanConditions;

	/**
	 * The kind of event of the base the subscriptions of the node are of.
	 */
	public static function getEventKind(): ProcessControlEventKind;
}
