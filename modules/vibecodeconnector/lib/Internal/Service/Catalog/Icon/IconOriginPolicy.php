<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\Icon;

use Bitrix\Main\ArgumentException;
use Bitrix\Vibecodeconnector\Internal\Repository\Pairing\PairingRepository;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\Origin\CatalogItemOrigin;
use Bitrix\Vibecodeconnector\Internal\Service\Endpoint\BaseEndpointProvider;

/**
 * Single source of truth for icon-origin checks: an icon URL is only allowed when its
 * origin (scheme + host + port) matches the Vibecode endpoint bound to the catalog item.
 */
final class IconOriginPolicy
{
	private readonly CatalogItemOrigin $origin;

	public function __construct(
		BaseEndpointProvider $baseEndpointProvider = new BaseEndpointProvider(),
		PairingRepository $pairingRepository = new PairingRepository(),
	) {
		$this->origin = new CatalogItemOrigin($baseEndpointProvider, $pairingRepository);
	}

	public function assertAllowed(string $iconUrl, ?string $pairingIss): void
	{
		if (!$this->origin->isSameOrigin($iconUrl, $pairingIss))
		{
			throw new ArgumentException('Icon URL origin is not allowed', 'iconUrl');
		}
	}
}
