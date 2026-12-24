<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Integration\AI\Security;

use Bitrix\Main\Security\Sign\Signer;

/**
 * Signs the pair messageId/botId which BizprocBot puts into the trigger data, so the chatHistory context of ai
 * returns the history only for a pair that the bot itself has seen.
 */
final class ChatHistoryParamsSigner
{
	private const SALT = 'bizproc.ai.chatHistory';

	private Signer $signer;

	public function __construct(?Signer $signer = null)
	{
		$this->signer = $signer ?? new Signer();
	}

	public function sign(int $messageId, int $botId): string
	{
		return $this->signer->getSignature($this->canonical($messageId, $botId), self::SALT);
	}

	public function isValid(mixed $messageId, mixed $botId, mixed $signature): bool
	{
		$messageId = is_scalar($messageId) ? (int)$messageId : 0;
		$botId = is_scalar($botId) ? (int)$botId : 0;

		if ($messageId <= 0 || $botId <= 0 || !is_string($signature) || $signature === '')
		{
			return false;
		}

		try
		{
			return (bool)$this->signer->validate($this->canonical($messageId, $botId), $signature, self::SALT);
		}
		catch (\Throwable)
		{
			// a signature which is not a hex string is malformed, not an error
			return false;
		}
	}

	/**
	 * The separator keeps the pairs (12, 34) and (1, 234) apart.
	 */
	private function canonical(int $messageId, int $botId): string
	{
		return $messageId . ':' . $botId;
	}
}
