<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Rule;

use Bitrix\Mobile\Internal\Entity\Marketing\Banner\BannerDefinition;
use Bitrix\Mobile\Internal\Entity\Marketing\RuleDefinition;
use Bitrix\Mobile\Internal\Service\Marketing\ChannelRuleSet;
use Bitrix\Mobile\Internal\Service\Marketing\Manifest\ManifestCatalog;

/**
 * The banners of the manifests as rules of the banner channel: a rule per banner, acting in its places,
 * its audience the conditions and its steps the choice. The set names its channel without reading, so the
 * registry asks for the rules only when the banner channel is asked about; the facts and operators are
 * judged by the registry, as for any rule.
 */
final class ManifestBannerRuleSet implements ChannelRuleSet
{
	public const CHANNEL = 'banner';
	public const CHOICE_STEP = BannerDefinition::CHOICE_STEP;

	/**
	 * @param ManifestCatalog|null $catalog the catalog of the configuration, taken when the rules are asked
	 */
	public function __construct(private readonly ?ManifestCatalog $catalog = null)
	{
	}

	public function getChannel(): string
	{
		return self::CHANNEL;
	}

	public function getRules(): array
	{
		$catalog = $this->catalog ?? ManifestCatalog::fromConfiguration();

		return array_map(self::ruleOf(...), $catalog->getBanners());
	}

	/**
	 * The rule of the banner channel a banner is: its code, its places, its audience as the conditions and its
	 * steps as the choice. Reads no catalog.
	 */
	public static function ruleOf(BannerDefinition $banner): RuleDefinition
	{
		return new RuleDefinition(
			$banner->code,
			self::CHANNEL,
			$banner->placements,
			$banner->audience,
			$banner->steps,
		);
	}
}
