<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\Origin;

use Bitrix\Vibecodeconnector\Internal\Repository\Pairing\PairingRepository;
use Bitrix\Vibecodeconnector\Internal\Service\Endpoint\BaseEndpointProvider;

final class CatalogItemOrigin
{
	public function __construct(
		private readonly BaseEndpointProvider $baseEndpointProvider = new BaseEndpointProvider(),
		private readonly PairingRepository $pairingRepository = new PairingRepository(),
	) {
	}

	public function resolveServerUrl(?string $pairingIss): string
	{
		if ($pairingIss === null || $pairingIss === '')
		{
			return $this->baseEndpointProvider->getBaseUrl();
		}

		$pairing = $this->pairingRepository->findByIss($pairingIss);
		if ($pairing === null || $pairing->endpointUrl === '')
		{
			return $this->baseEndpointProvider->getBaseUrl();
		}

		return $pairing->endpointUrl;
	}

	public function isSameOrigin(string $url, ?string $pairingIss): bool
	{
		return $this->origin($url) === $this->origin($this->resolveServerUrl($pairingIss));
	}

	private function origin(string $url): string
	{
		$parts = parse_url($url);
		$scheme = strtolower((string)($parts['scheme'] ?? ''));
		$host = strtolower((string)($parts['host'] ?? ''));
		$port = $parts['port'] ?? $this->defaultPort($scheme);

		return $scheme . '://' . $host . ':' . $port;
	}

	private function defaultPort(string $scheme): int
	{
		return $scheme === 'https' ? 443 : 80;
	}
}
