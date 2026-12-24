<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\Im;

use Bitrix\Im\V2\Service\Locator;
use Bitrix\Im\V2\Service\PortalAllowedReactionsPolicy;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

final class PortalAllowedReactions
{
	private ?PortalAllowedReactionsPolicy $policy = null;

	public function __construct()
	{
		if (
			Loader::includeModule('im')
			&& method_exists(Locator::class, 'getPortalAllowedReactionsPolicy')
		)
		{
			$policy = Locator::getPortalAllowedReactionsPolicy();
			$this->policy = $policy->isAvailable() ? $policy : null;
		}
	}

	public function isAvailable(): bool
	{
		return $this->policy !== null;
	}

	/**
	 * @return string[]|null null — all reactions are allowed
	 */
	public function getReactions(): ?array
	{
		$reactions = $this->policy?->getReactions();

		return $reactions === null ? null : array_values($reactions);
	}

	/**
	 * @return string[]
	 */
	public function getVisibleReactions(): array
	{
		return array_values($this->policy?->getVisibleReactions() ?? []);
	}

	/**
	 * @return string[]
	 */
	public function getMandatoryReactions(): array
	{
		return array_values($this->policy?->getMandatoryReactions() ?? []);
	}

	public function save(array $reactions): Result
	{
		return $this->policy?->save($reactions) ?? new Result();
	}
}