<?php

namespace Bitrix\BIConnector\Access\Table;

use Bitrix\BIConnector\Access\Rls\RlsAccess;

/**
 * The answer of the row access gate to a data or explain request: let in with the checked access, or refused
 * with one of the protocol codes. The codes are a contract with the Trino plugin and Superset.
 */
final class RlsAccessDecision
{
	public const ERROR_CHANGED = 'ROW_RULES_CHANGED';
	public const ERROR_REQUIRED = 'ROW_RULES_REQUIRED';
	public const ERROR_UNAVAILABLE = 'ROW_RULES_UNAVAILABLE';

	private function __construct(
		private readonly bool $isAllowed,
		private readonly ?RlsAccess $rlsAccess = null,
		private readonly ?string $errorCode = null,
	)
	{
	}

	/**
	 * The rules are off: nothing was checked, and nothing is handed on.
	 */
	public static function skip(): self
	{
		return new self(true);
	}

	public static function allow(RlsAccess $access): self
	{
		return new self(true, $access);
	}

	/**
	 * @param string $errorCode One of ERROR_*.
	 */
	public static function refuse(string $errorCode): self
	{
		return new self(false, errorCode: $errorCode);
	}

	public function isAllowed(): bool
	{
		return $this->isAllowed;
	}

	public function getErrorCode(): ?string
	{
		return $this->errorCode;
	}

	/**
	 * @return RlsAccess|null Null when the request was refused or not checked at all.
	 */
	public function getRlsAccess(): ?RlsAccess
	{
		return $this->rlsAccess;
	}

	/**
	 * @return string|null The fingerprint the answer confirms; only a restricted access has one.
	 */
	public function getHeaderFingerprint(): ?string
	{
		if ($this->rlsAccess?->getStatus() !== RlsAccess::RESTRICTED)
		{
			return null;
		}

		return $this->rlsAccess->getRowFingerprint();
	}
}
