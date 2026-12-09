<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\Delete;

final readonly class CatalogApplicationDeleteReply
{
	private const KIND_SUCCESS = 'success';
	private const KIND_ERROR = 'error';
	private const KIND_UNREADABLE = 'unreadable';

	private function __construct(
		private string $kind,
		private array $data = [],
		private array $errorCodes = [],
	)
	{
	}

	public static function success(array $data): self
	{
		return new self(self::KIND_SUCCESS, data: $data);
	}

	/**
	 * @param list<string> $errorCodes
	 */
	public static function error(array $errorCodes): self
	{
		return new self(self::KIND_ERROR, errorCodes: array_values($errorCodes));
	}

	public static function unreadable(): self
	{
		return new self(self::KIND_UNREADABLE);
	}

	public function isSuccess(): bool
	{
		return $this->kind === self::KIND_SUCCESS;
	}

	public function isError(): bool
	{
		return $this->kind === self::KIND_ERROR;
	}

	public function isUnreadable(): bool
	{
		return $this->kind === self::KIND_UNREADABLE;
	}

	public function getData(): array
	{
		return $this->data;
	}

	/**
	 * @return list<string>
	 */
	public function getErrorCodes(): array
	{
		return $this->errorCodes;
	}
}
