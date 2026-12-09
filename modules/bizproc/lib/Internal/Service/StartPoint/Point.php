<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\StartPoint;

/**
 * A start point of a template: the section of the trigger and its event. The point id is
 * `<sectionKey>|<lower TRIGGER_TYPE>`, the unavailable module has one point without an event.
 */
final class Point
{
	public function __construct(
		public readonly string $sectionKey,
		public readonly string $sectionLabel,
		public readonly string $pointId,
		public readonly string $label,
	)
	{
	}
}
