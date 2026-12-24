<?php

namespace Bitrix\MessageService\Providers\CallbackAuth;

use Bitrix\Main\Type\DateTime;
use Bitrix\MessageService\MessageType;
use Bitrix\MessageService\Providers\Base\Option;

/**
 * The three states of a callback request: a matching token, no token (the legacy window alone
 * may accept it) and a foreign non-empty token (always refused, even inside the window).
 */
final class Guard
{
	private string $senderId;
	private ?string $providedToken;
	private int $attempt;
	private bool $legacyAllowed;
	private bool $malformedToken;
	private bool $legacy = false;
	private ?TokenManager $tokenManager = null;

	public function __construct(
		string $senderId,
		?string $providedToken,
		int $attempt = 1,
		bool $legacyAllowed = true,
		bool $malformedToken = false
	)
	{
		$this->senderId = $senderId;
		$this->providedToken = $providedToken;
		$this->attempt = $attempt;
		$this->legacyAllowed = $legacyAllowed;
		$this->malformedToken = $malformedToken;
	}

	public function authorize(): void
	{
		// A token that arrived but is not a string (token[]=…) is treated as a foreign token:
		// it must never fall into the "no token" branch of the legacy window.
		if ($this->malformedToken)
		{
			$this->deny();
		}

		if ($this->providedToken === null || $this->providedToken === '')
		{
			if ($this->legacyAllowed && (new LegacyWindow())->isOpen())
			{
				$this->legacy = true;

				return;
			}

			$this->deny();
		}

		if (!$this->tokens()->verify($this->providedToken))
		{
			$this->deny();
		}
	}

	public function isLegacyMode(): bool
	{
		return $this->legacy;
	}

	public function assertPreMigration(?DateTime $dateInsert, ?int $attempt = null): void
	{
		$attempt ??= $this->attempt;

		if ((new LegacyWindow())->isPreMigration($dateInsert))
		{
			(new Log())->neutral($this->senderId, Log::CATEGORY_LEGACY, $attempt);

			return;
		}

		$this->deny($attempt);
	}

	private function tokens(): TokenManager
	{
		$this->tokenManager ??= new TokenManager(
			$this->senderId,
			new Option(MessageType::SMS, $this->senderId)
		);

		return $this->tokenManager;
	}

	private function deny(?int $attempt = null): never
	{
		(new Log())->neutral($this->senderId, Log::CATEGORY_DENIED, $attempt ?? $this->attempt);

		throw new DeniedException();
	}
}
