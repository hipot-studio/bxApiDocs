<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Interface;

/**
 * Activity able to build an additional result its saved node does not carry, e.g. a node saved before the
 * activity started to store that result in its properties.
 *
 * The runtime detects the provider by the public static method name, so an activity of another module may
 * declare the method without implementing this interface and keep loading with an older bizproc.
 */
interface MissingAdditionalResultProvider
{
	/**
	 * Called only for a node whose additional result key is absent or is not an array; no instance is created.
	 *
	 * @param string $propertyKey Key from ADDITIONAL_RESULT of the activity description.
	 * @param array $properties Properties of the saved node.
	 * @return array|null Package of `id => field description` in the RETURN format, or null when nothing is built.
	 */
	public static function getMissingAdditionalResult(string $propertyKey, array $properties): ?array;
}
