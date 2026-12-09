<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\Origin;

use Bitrix\Main\ArgumentException;

final class ExternalApiUrlPolicy
{
	public function __construct(
		private readonly CatalogItemOrigin $origin = new CatalogItemOrigin(),
	) {
	}

	public function assertAllowed(?string $url, ?string $pairingIss): ?string
	{
		if ($url !== null && $this->check($url, $pairingIss) !== null)
		{
			throw new ArgumentException('External API URL is not allowed', 'externalApiUrl');
		}

		return $url;
	}

	public function check(string $url, ?string $pairingIss): ?string
	{
		$parts = parse_url($url);
		if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https')
		{
			return 'INSECURE_BASE_URL';
		}

		if (!$this->origin->isSameOrigin($url, $pairingIss))
		{
			return 'FOREIGN_HOST';
		}

		if (
			isset($parts['user'])
			|| isset($parts['pass'])
			|| isset($parts['query'])
			|| isset($parts['fragment'])
			|| !preg_match('#^/v1/applications/([^/]+)/api/$#', $parts['path'] ?? '', $matches)
		)
		{
			return 'INSECURE_BASE_URL';
		}

		$segment = rawurldecode($matches[1]);
		if (in_array($segment, ['.', '..'], true) || strpbrk($segment, '/\\') !== false)
		{
			return 'INSECURE_BASE_URL';
		}

		return null;
	}
}
