<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;

final class GooglePickerTokenValidator
{
	public function __construct(private readonly ?HttpClient $client = null)
	{
	}

	public function validate(string $token, string $clientId): ?bool
	{
		if ($token === '')
		{
			return false;
		}

		$http = $this->client ?? new HttpClient(['socketTimeout' => 5, 'streamTimeout' => 5]);
		$body = $http->get(\CGoogleOAuthInterface::TOKENINFO_URL . '?access_token=' . urlencode($token));
		if (in_array((int)$http->getStatus(), [400, 401], true))
		{
			return false;
		}
		if ($body === false || (int)$http->getStatus() !== 200)
		{
			return null;
		}

		try
		{
			$info = Json::decode($body);
		}
		catch (ArgumentException)
		{
			return null;
		}

		$audience = is_array($info) ? ($info['audience'] ?? $info['aud'] ?? null) : null;

		return is_string($audience) && $audience !== '' ? $audience === trim($clientId) : null;
	}
}
