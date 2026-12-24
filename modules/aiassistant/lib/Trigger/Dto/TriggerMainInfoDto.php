<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Dto;

class TriggerMainInfoDto
{
	public function __construct(
		public readonly int $id,
		public readonly ?string $code,
		public readonly string $classForWork,
		public readonly string $moduleName,
		public readonly bool $isActive,
		public readonly ?string $restartRule,
		public readonly ?int $restartTimeValue,
		public readonly bool $enableUserLock,
		public readonly int $userLockTime,
		public readonly bool $enableConcurrencyLock,
		public readonly int $concurrencyLockTime,
	)
	{
	}

	public static function fromArray(array $row): self
	{
		return new self(
			id: (int)($row['ID'] ?? 0),
			code: isset($row['CODE']) ? (string)$row['CODE'] : null,
			classForWork: (string)($row['CLASS_FOR_WORK'] ?? ''),
			moduleName: (string)($row['MODULE_NAME'] ?? ''),
			isActive: (bool)($row['IS_ACTIVE'] ?? false),
			restartRule: isset($row['RESTART_RULE']) ? (string)$row['RESTART_RULE'] : null,
			restartTimeValue: isset($row['RESTART_TIME_VALUE']) ? (int)$row['RESTART_TIME_VALUE'] : null,
			enableUserLock: (bool)($row['ENABLE_USER_LOCK'] ?? false),
			userLockTime: (int)($row['USER_LOCK_TIME'] ?? 0),
			enableConcurrencyLock: (bool)($row['ENABLE_CONCURRENCY_LOCK'] ?? false),
			concurrencyLockTime: (int)($row['CONCURRENCY_LOCK_TIME'] ?? 0),
		);
	}
}
