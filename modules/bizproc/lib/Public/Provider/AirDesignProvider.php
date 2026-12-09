<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider;

use Bitrix\Bizproc\Internal\Config\AirDesignFeature;

/**
 * The answer to "is the Air view on in this request" for the other modules: the rule lives in the gate
 * {@see AirDesignFeature} alone, a caller gets its answer as is.
 *
 * A caller checks the class with class_exists, so the signature stays and the class is not removed.
 */
final class AirDesignProvider
{
	public function isEnabled(): bool
	{
		return AirDesignFeature::isEnabled();
	}
}
