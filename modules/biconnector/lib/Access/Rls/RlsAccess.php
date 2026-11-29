<?php

namespace Bitrix\BIConnector\Access\Rls;

/**
 * Access of a user to the rows of one table.
 */
final class RlsAccess
{
	public const NO_ACCESS = 'no_access';
	public const UNRESTRICTED = 'unrestricted';
	public const RESTRICTED = 'restricted';
	public const FAILED = 'failed';

	public const ERROR_SECRET_MISSING = 'ROW_FP_SECRET_MISSING';
	public const ERROR_RULE_UNREADABLE = 'RULE_UNREADABLE';
	public const ERROR_TOKEN_UNKNOWN = 'TOKEN_UNKNOWN';
	public const ERROR_ORG_FAILED = 'ORG_FAILED';
	public const ERROR_EVAL_FAILED = 'EVAL_FAILED';

	private function __construct(
		private readonly string $status,
		private readonly ?RlsConditionCollection $collection = null,
		private readonly ?string $rowFingerprint = null,
		private readonly ?string $errorCode = null,
	)
	{
	}

	public static function noAccess(): self
	{
		return new self(self::NO_ACCESS);
	}

	public static function unrestricted(): self
	{
		return new self(self::UNRESTRICTED);
	}

	public static function restricted(RlsConditionCollection $collection, string $rowFingerprint): self
	{
		return new self(self::RESTRICTED, $collection, $rowFingerprint);
	}

	/**
	 * @param string $errorCode One of ERROR_*.
	 */
	public static function failed(string $errorCode): self
	{
		return new self(self::FAILED, errorCode: $errorCode);
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function getConditions(): ?RlsConditionCollection
	{
		return $this->collection;
	}

	public function getRowFingerprint(): ?string
	{
		return $this->rowFingerprint;
	}

	public function getErrorCode(): ?string
	{
		return $this->errorCode;
	}
}
