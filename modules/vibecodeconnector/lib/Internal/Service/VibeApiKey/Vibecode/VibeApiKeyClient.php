<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\VibeApiKey\Vibecode;

use Bitrix\Main\Result;
use Bitrix\Main\Security\Random;
use Bitrix\Vibecodeconnector\Internal\Service\Vibecode\AbstractMicroserviceClient;
use Bitrix\Vibecodeconnector\Internal\Service\Vibecode\VibecodeUserFields;

final class VibeApiKeyClient extends AbstractMicroserviceClient
{
	use VibecodeUserFields;

	private const ACTION = 'apiKey.issue';

	public function issue(int $userId, string $consumer): Result
	{
		return $this->performRequest(
			self::ACTION,
			$this->buildVibecodeUserFields($userId)
				+ ['consumer' => $consumer, 'ts' => time(), 'nonce' => Random::getString(32, true)],
		);
	}
}
