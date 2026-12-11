<?php

declare(strict_types=1);

namespace Bitrix\Market\Internal\Integration\Bitrix24;

use Bitrix\Bitrix24\Feature;
use Bitrix\Main\Loader;
use Bitrix\Rest\Public\Provider\ApplicationProvider;
use Bitrix\Rest\Public\Provider\Params\ApplicationFilter;
use Bitrix\Rest\Public\Provider\Params\ApplicationOrigin;
use Throwable;

readonly class ApplicationLimitAdapter
{
	private const COUNT_CACHE_TTL = 86400;

	public function __construct(
		private ?ApplicationProvider $applicationProvider = null,
	)
	{}

	public function getLimitProjection(): array
	{
		try
		{
			if (!$this->isBitrix24Available())
			{
				return self::unknownLimitProjection();
			}

			$rawLimit = $this->getVariable('market_application_limit');
			if ($rawLimit === null)
			{
				return self::emptyLimitProjection('notApplicable');
			}

			$limit = self::normalizeLimit($rawLimit);
			if ($limit === null)
			{
				return self::unknownLimitProjection();
			}

			$count = $this->resolveApplicationProvider()?->getCount(self::marketApplicationFilter(), self::COUNT_CACHE_TTL);
			if (!is_int($count) || $count < 0)
			{
				return self::unknownLimitProjection();
			}

			return [
				'state' => $limit === -1 ? 'unlimited' : 'finite',
				'count' => $count,
				'limit' => $limit === -1 ? null : $limit,
				'configuredLimit' => $limit === -1
					? $this->getConfiguredLimit()
					: $limit,
				'exceeded' => $limit === -1 ? false : $count > $limit,
				'installationBlocked' => $limit === -1 ? false : $count >= $limit,
			];
		}
		catch (Throwable)
		{
			return self::unknownLimitProjection();
		}
	}

	public function getCountedApplicationCodes(): array
	{
		try
		{
			$codes = $this->resolveApplicationProvider()?->getCodes(self::marketApplicationFilter());
			if (!is_array($codes))
			{
				return [];
			}

			$result = [];
			foreach ($codes as $code)
			{
				if (is_string($code) && $code !== '')
				{
					$result[$code] = $code;
				}
			}

			return array_values($result);
		}
		catch (Throwable)
		{
			return [];
		}
	}

	protected function isBitrix24Available(): bool
	{
		return Loader::includeModule('bitrix24');
	}

	protected function getVariable(string $name): mixed
	{
		return Feature::getVariable($name);
	}

	protected function getEditionVariable(string $name): mixed
	{
		return Feature::getEditionVariable($name);
	}

	protected function isVariableCustomized(string $name): bool
	{
		return Feature::isVariableCustomized($name);
	}

	private function getConfiguredLimit(): ?int
	{
		try
		{
			$raw = $this->isVariableCustomized('market_application_limit')
				? $this->getVariable('market_application_limit')
				: $this->getEditionVariable('market_application_tariff_limit');

			return self::normalizeLimit($raw);
		}
		catch (Throwable)
		{
			return null;
		}
	}

	private function resolveApplicationProvider(): ?ApplicationProvider
	{
		return $this->applicationProvider ?? (Loader::includeModule('rest') ? new ApplicationProvider() : null);
	}

	private static function marketApplicationFilter(): ApplicationFilter
	{
		return new ApplicationFilter(installed: true, origin: ApplicationOrigin::Marketplace, excludeImmune: true);
	}

	private static function normalizeLimit(mixed $limit): ?int
	{
		if (is_int($limit))
		{
			return $limit >= -1 ? $limit : null;
		}
		if (!is_string($limit) || preg_match('/^-?\d+$/D', $limit) !== 1)
		{
			return null;
		}
		$normalized = filter_var($limit, FILTER_VALIDATE_INT);

		return is_int($normalized) && $normalized >= -1 ? $normalized : null;
	}

	private static function unknownLimitProjection(): array
	{
		return self::emptyLimitProjection('unknown');
	}

	private static function emptyLimitProjection(string $state): array
	{
		return [
			'state' => $state,
			'count' => null,
			'limit' => null,
			'configuredLimit' => null,
			'exceeded' => null,
			'installationBlocked' => null,
		];
	}
}
