<?php

declare(strict_types=1);

namespace Bitrix\Lists\Integration\Bizproc;

use Bitrix\Bizproc\Public\Provider\AirDesignProvider;
use Bitrix\Main\Loader;

/**
 * Asks bizproc whether the Air view is on in this request.
 *
 * bizproc may be older than lists and have no provider yet: then the answer is false and the screen keeps
 * its legacy view.
 */
final class AirDesign
{
	private static ?\Closure $probe = null;

	public static function isEnabled(): bool
	{
		$answer = self::$probe !== null ? (self::$probe)() : self::askProvider();

		return $answer === true;
	}

	/**
	 * A test answers for bizproc through the probe: a bool is the answer of the provider, null means bizproc
	 * has no provider; null in place of the probe restores the call to bizproc.
	 *
	 * @internal tests
	 */
	public static function setProbe(?\Closure $probe): void
	{
		self::$probe = $probe;
	}

	private static function askProvider(): ?bool
	{
		if (!Loader::includeModule('bizproc') || !class_exists(AirDesignProvider::class))
		{
			return null;
		}

		return (new AirDesignProvider())->isEnabled();
	}
}
