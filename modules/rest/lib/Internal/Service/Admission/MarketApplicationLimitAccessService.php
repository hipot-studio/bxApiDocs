<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Admission;

use Bitrix\Main\DB\ConnectionException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Rest\Internal\Entity\Application\AppOrigin;
use Bitrix\Rest\Internal\Exception\Application\InvalidAppStatusException;
use Bitrix\Rest\Internal\Repository\Application\AppFilter;
use Bitrix\Rest\Internal\Repository\Application\AppRepository;
use Bitrix\Rest\Marketplace\Immune;
use Bitrix\Rest\Service\ServiceContainer;

final class MarketApplicationLimitAccessService
{
	public function __construct(private readonly ?AppRepository $repository = null)
	{
	}

	public function isDeniedFor(string|int $applicationId): bool
	{
		if ($applicationId === '' || (is_int($applicationId) && $applicationId <= 0))
		{
			return false;
		}

		try
		{
			$tariff = ServiceContainer::getInstance()->getVibePlusTariffAccessService();
			if ($tariff->getRestAccessAvailability() === true)
			{
				return false;
			}

			$limit = $tariff->getMarketApplicationLimit();
			if ($limit === null || $limit === -1)
			{
				return false;
			}

			$repository = $this->repository ?? ServiceLocator::getInstance()->get('rest.repository.app');
			$immuneCodes = Immune::getList();

			$filter = (new AppFilter())
				->installed()
				->origin(AppOrigin::Marketplace)
				->excludeImmuneCodes($immuneCodes)
			;

			if ($repository->getCount($filter, 86400) <= $limit)
			{
				return false;
			}

			$app = $repository->findLimitAccessData($applicationId);
			if ($app === null || !$app->installed || $app->origin !== AppOrigin::Marketplace)
			{
				return false;
			}

			return !in_array($app->code, $immuneCodes, true) && !in_array($app->clientId, $immuneCodes, true);
		}
		catch (ConnectionException|SqlQueryException|InvalidAppStatusException)
		{
			return false;
		}
	}
}
