<?php

declare(strict_types=1);

namespace Bitrix\Market\Internal\Integration\Bitrix24;

use Bitrix\Bitrix24\Public\Provider\License\VibePlusMarketProvider;
use Bitrix\Bitrix24\Public\ValueObject\VibePlusCta;
use Bitrix\Main\Loader;
use Throwable;

final readonly class VibePlusUpsellAdapter
{
	public function __construct(
		private ?VibePlusMarketProvider $provider = null,
	)
	{}

	public function getUpsellAction(): ?array
	{
		try
		{
			$target = $this->resolveProvider()?->getBuyUrl();
			if ($target === null || !VibePlusCta::isTargetValid($target))
			{
				return null;
			}

			return [
				'type' => 'buy',
				'target' => $target,
			];
		}
		catch (Throwable)
		{
			return null;
		}
	}

	public function getTransitionState(): array
	{
		try
		{
			$state = $this->resolveProvider()?->getTransitionState();
			$active = $state['active'] ?? null;
			$endsAt = $state['endsAt'] ?? null;
			if (!is_bool($active) || ($endsAt !== null && (!is_int($endsAt) || $endsAt <= 0)))
			{
				return self::inactiveTransitionState();
			}

			return [
				'active' => $active,
				'endsAt' => $active ? $endsAt : null,
			];
		}
		catch (Throwable)
		{
			return self::inactiveTransitionState();
		}
	}

	private function resolveProvider(): ?VibePlusMarketProvider
	{
		if ($this->provider !== null)
		{
			return $this->provider;
		}

		if (!Loader::includeModule('bitrix24') || !class_exists(VibePlusMarketProvider::class))
		{
			return null;
		}

		return new VibePlusMarketProvider();
	}

	private static function inactiveTransitionState(): array
	{
		return [
			'active' => false,
			'endsAt' => null,
		];
	}
}
