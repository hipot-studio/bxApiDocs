<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Manifest;

/**
 * What BannerParser::check() finds in a banner: every fault, the code when it is valid, and the checked form
 * when there is no fault.
 *
 * @phpstan-import-type NormalizedBanner from BannerParser
 */
final readonly class BannerCheck
{
	/**
	 * @param list<ManifestException> $faults in the order of the checks of BannerParser::normalize()
	 * @param string|null $code the code of the banner when its check passed, whatever the other faults
	 * @param NormalizedBanner|null $normalized the checked form, only when there is no fault
	 */
	public function __construct(
		public array $faults,
		public ?string $code,
		public ?array $normalized,
	)
	{
	}
}
