<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\Delete;

use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\CatalogItem;
use Bitrix\Vibecodeconnector\Internal\Repository\Pairing\PairingRepository;
use Bitrix\Vibecodeconnector\Internal\Service\Endpoint\BaseEndpointProvider;

class CatalogApplicationDeleteClientFactory
{
	public function __construct(
		private readonly BaseEndpointProvider $baseEndpoints = new BaseEndpointProvider(),
		private readonly PairingRepository $pairingRepository = new PairingRepository(),
	)
	{
	}

	public function forItem(CatalogItem $item): CatalogApplicationDeleteClient
	{
		return new CatalogApplicationDeleteClient($this->resolveEndpointUrl($item->getPairingIss()));
	}

	private function resolveEndpointUrl(?string $pairingIss): string
	{
		if ($pairingIss !== null && $pairingIss !== '')
		{
			$pairing = $this->pairingRepository->findByIss($pairingIss);
			if ($pairing !== null && $pairing->endpointUrl !== '')
			{
				return $pairing->endpointUrl;
			}
		}

		return $this->baseEndpoints->getBaseUrl();
	}
}
