<?php

declare(strict_types=1);

namespace Bitrix\Market\Public\Provider;

use Bitrix\Market\Internal\Entities\InstalledApplicationPage;
use Bitrix\Market\Internal\Enum\InstalledApplicationGroup;
use Bitrix\Market\Internal\Integration\Bitrix24\InstalledApplicationPolicy;
use Bitrix\Market\Internal\Integration\Rest\InstalledApplicationSource;
use Bitrix\Market\Internal\Repository\InstalledApplicationRepository;
use Bitrix\Market\Internal\Services\ApplicationPricePolicyService;
use Bitrix\Market\Public\Provider\Params\InstalledApplicationListParams;

class InstalledApplicationProvider
{
	public function __construct(
		private readonly InstalledApplicationRepository $repository = new InstalledApplicationRepository(),
		private readonly InstalledApplicationSource $source = new InstalledApplicationSource(),
		private readonly InstalledApplicationPolicy $policy = new InstalledApplicationPolicy(),
	)
	{
	}

	/**
	 * Returns independently paginated groups, or null for the legacy list.
	 *
	 * @param InstalledApplicationListParams $params
	 * @return array{groups: array<string, InstalledApplicationPage>, totalCount: int}|null
	 */
	public function getGroups(InstalledApplicationListParams $params): ?array
	{
		if (!$this->policy->isActive() || !$this->source->supportsListRead())
		{
			return null;
		}
		if ($params->group === null && $params->page !== 1)
		{
			$params = new InstalledApplicationListParams(
				limitMode: $params->limitMode, updatesOnly: $params->updatesOnly,
				pageSize: $params->pageSize,
			);
		}
		$immuneCodes = $this->source->getImmuneCodes();
		$countedCodes = $params->limitMode ? $this->source->getCountedCodes() : null;
		$updateCodes = $params->updatesOnly ? $this->source->getUpdateCodes() : null;
		$groups = [];
		$totalCount = 0;
		foreach (InstalledApplicationGroup::values() as $group)
		{
			$criteria = $this->getCriteria($params, $group, $immuneCodes, $countedCodes, $updateCodes);
			if ($params->group === null || $params->group === $group)
			{
				$page = $this->repository->findPage(...$criteria, page: $params->page, pageSize: $params->pageSize);
				$groups[$group] = $page;
				$totalCount += $page->getCount();
			}
			else
			{
				$totalCount += $this->repository->count(...$criteria);
			}
		}

		return ['groups' => $groups, 'totalCount' => $totalCount];
	}

	/**
	 * Projects the ordinary price badge in an already active installed group.
	 *
	 * @param string $ordinaryPolicy
	 * @param string $group
	 * @return string
	 */
	public function getPricePolicy(string $ordinaryPolicy, string $group): string
	{
		return (new ApplicationPricePolicyService(policy: $this->policy, source: $this->source))
			->getInstalledGroupDisplayPolicy($group) ?? $ordinaryPolicy
		;
	}

	private function getCriteria(
		InstalledApplicationListParams $params,
		string $group,
		array $immuneCodes,
		?array $countedCodes,
		?array $updateCodes,
	): array
	{
		if (!in_array($group, InstalledApplicationGroup::values(), true))
		{
			throw new \InvalidArgumentException('Invalid installed application group.');
		}
		$filter = ['active' => $params->limitMode ? null : true, 'installed' => $params->limitMode ? true : null];
		$codes = $group === InstalledApplicationGroup::Immune->value
			? $immuneCodes
			: ($params->limitMode ? ($countedCodes ?? []) : null);
		if ($codes !== null && $group === InstalledApplicationGroup::Main->value)
		{
			$codes = array_values(array_diff($codes, $immuneCodes));
		}
		if ($params->updatesOnly)
		{
			$codes = $codes === null ? ($updateCodes ?? []) : array_values(array_intersect($codes, $updateCodes ?? []));
		}
		$filter['codes'] = $codes;
		$filter['excludedCodes'] = $group === InstalledApplicationGroup::Main->value ? $immuneCodes : [];

		return $filter;
	}
}
