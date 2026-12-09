<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AutomationStat;

/**
 * The state of a template shown beside its metrics: one server rule, so the page never has to infer it.
 *
 * Forgotten processes call for attention whatever the statistics say. No forgotten processes is a healthy
 * template only while the statistics of its starts are known; without them, or without the count of the
 * forgotten itself, nothing can be claimed about it.
 */
enum TemplateHealthState: string
{
	case Attention = 'attention';
	case Ok = 'ok';
	case Unknown = 'unknown';

	/**
	 * @param int|null $forgotten The forgotten processes of the template; null when the count failed.
	 * @param int|null $started The starts over the window; null when they are not known.
	 */
	public static function fromMetrics(?int $forgotten, ?int $started): self
	{
		if ($forgotten !== null && $forgotten > 0)
		{
			return self::Attention;
		}

		if ($forgotten === 0 && $started !== null)
		{
			return self::Ok;
		}

		return self::Unknown;
	}
}
