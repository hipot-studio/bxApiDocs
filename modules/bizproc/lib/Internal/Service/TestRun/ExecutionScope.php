<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TestRun;

/**
 * A production frame pushed above a test one keeps a production run nested in a substituted activity apart from it.
 */
final class ExecutionScope
{
	/** @var bool[] */
	private static array $frames = [];

	public static function run(bool $isTestRun, \Closure $code): mixed
	{
		if (!$isTestRun && self::$frames === [])
		{
			return $code();
		}

		self::$frames[] = $isTestRun;

		try
		{
			return $code();
		}
		finally
		{
			array_pop(self::$frames);
		}
	}

	public static function runActivity(object $activity, \Closure $code): mixed
	{
		return self::run(
			$activity instanceof \CBPActivity && ActivityDecisionApplicator::isSubstitution($activity),
			$code,
		);
	}

	public static function suppressesAutomation(): bool
	{
		return (self::$frames !== [] && self::$frames[array_key_last(self::$frames)]) || NewDocumentScope::isOpen();
	}
}
