<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Mailbox\Avatar;

use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class AvatarChange
{
	public const OPERATION_REPLACE = 'replace';
	public const OPERATION_DELETE = 'delete';
	public const OPERATION_PROVIDER = 'provider';
	public const OPERATION_DETACH = 'detach';
	public const ERROR_INVALID_CHANGE = 'MAIL_AVATAR_INVALID_CHANGE';

	/** Keys every operation carries besides the two shared ones; an operation accepts nothing else. */
	private const OPERATION_KEYS = [
		self::OPERATION_REPLACE => 'uploadToken',
		self::OPERATION_DELETE => null,
		self::OPERATION_PROVIDER => 'expectedAccount',
		self::OPERATION_DETACH => null,
	];

	private function __construct(
		public readonly string $operation,
		public readonly int $expectedRevision,
		public readonly ?string $uploadToken,
		public readonly ?string $expectedAccount,
	)
	{
	}

	public static function fromArray(mixed $data): Result
	{
		$result = new Result();
		if (!is_array($data) || !self::isValid($data))
		{
			return $result->addError(new Error(self::ERROR_INVALID_CHANGE, self::ERROR_INVALID_CHANGE));
		}

		return $result->setData([
			'change' => new self(
				$data['operation'],
				$data['expectedRevision'],
				$data['uploadToken'] ?? null,
				$data['expectedAccount'] ?? null,
			),
		]);
	}

	private static function isValid(array $data): bool
	{
		$operation = $data['operation'] ?? null;
		$revision = $data['expectedRevision'] ?? null;
		if (
			!is_string($operation)
			|| !array_key_exists($operation, self::OPERATION_KEYS)
			|| !is_int($revision)
			|| $revision < 0
		)
		{
			return false;
		}

		$keys = ['operation', 'expectedRevision'];
		$ownKey = self::OPERATION_KEYS[$operation];
		if ($ownKey !== null)
		{
			$keys[] = $ownKey;
			$value = $data[$ownKey] ?? null;
			if (!is_string($value) || trim($value) === '')
			{
				return false;
			}
		}

		return array_diff(array_keys($data), $keys) === [];
	}
}
