<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Rest;

final class SignedUserRestPolicyDecision
{
	private function __construct(
		private readonly bool $allowed,
		private readonly ?string $errorDescription,
		private readonly bool $useFullScopeEnvelope,
		private readonly ?string $scope,
	)
	{
	}

	public static function allow(bool $useFullScopeEnvelope = false, ?string $scope = ''): self
	{
		return new self(true, null, $useFullScopeEnvelope, $scope);
	}

	public static function deny(string $errorDescription): self
	{
		return new self(false, $errorDescription, false, '');
	}

	public function isAllowed(): bool
	{
		return $this->allowed;
	}

	public function getErrorDescription(): ?string
	{
		return $this->errorDescription;
	}

	public function shouldUseFullScopeEnvelope(): bool
	{
		return $this->useFullScopeEnvelope;
	}

	/**
	 * `null` means "reuse the current server/request scope" (used for token continuations).
	 */
	public function getScope(): ?string
	{
		return $this->scope;
	}
}
