<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Storage;

use Bitrix\Bizproc\Internal\Model\StorageFieldTable;
use Bitrix\Bizproc\Internal\Model\StorageRecordDataTable;
use Bitrix\Bizproc\Internal\Model\StorageRecordFieldTable;
use Bitrix\Bizproc\Internal\Model\StorageTypeTable;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\MysqlCommonConnection;
use Bitrix\Main\DB\SqlExpression;

final class StorageLimitsService
{
	public const BANNER_STATE_WARNING = 'warning';
	public const BANNER_STATE_BLOCKED = 'blocked';
	public const MAX_DISK_BUFFER_MB = 1024 * 1024;

	private const MAX_FIELDS_PER_STORAGE = 50;
	private const OPTION_DISK_BLOCK_BUFFER_MB = 'storage_disk_block_buffer';
	private const OPTION_DISK_WARNING_BUFFER_MB = 'storage_disk_warning_buffer';
	private const DEFAULT_DISK_BLOCK_BUFFER_MB = 1024;
	private const DEFAULT_DISK_WARNING_BUFFER_MB = 2048;

	/** The entities of the storage tables, their size is read by the table names of these classes. */
	private const STORAGE_TABLE_NAMES = [
		StorageRecordFieldTable::class,
		StorageRecordDataTable::class,
		StorageFieldTable::class,
		StorageTypeTable::class,
	];

	private readonly RemainingDiskSpaceProviderInterface $remainingDiskSpaceProvider;
	private ?int $remainingDiskBytes = null;
	private bool $isRemainingDiskBytesResolved = false;

	public function __construct(RemainingDiskSpaceProviderInterface $remainingDiskSpaceProvider)
	{
		$this->remainingDiskSpaceProvider = $remainingDiskSpaceProvider;
	}

	public function getMaxFieldsPerStorage(): int
	{
		return self::MAX_FIELDS_PER_STORAGE;
	}

	public function getRemainingDiskBytes(): ?int
	{
		if (!$this->isRemainingDiskBytesResolved)
		{
			$this->remainingDiskBytes = $this->remainingDiskSpaceProvider->getRemainingBytes();
			$this->isRemainingDiskBytesResolved = true;
		}

		return $this->remainingDiskBytes;
	}

	public function shouldBlockWrite(): bool
	{
		$remaining = $this->getRemainingDiskBytes();

		return $remaining !== null && $remaining <= $this->getBlockBufferBytes();
	}

	public function getBannerState(): ?string
	{
		$remaining = $this->getRemainingDiskBytes();
		if ($remaining === null)
		{
			return null;
		}

		if ($remaining <= $this->getBlockBufferBytes())
		{
			return self::BANNER_STATE_BLOCKED;
		}

		if ($remaining <= $this->getWarningBufferBytes())
		{
			return self::BANNER_STATE_WARNING;
		}

		return null;
	}

	public static function isValidDiskBufferMb(string $sizeMb): bool
	{
		$sizeMb = trim($sizeMb);

		return preg_match('/^[0-9]+$/D', $sizeMb) === 1 && (int)$sizeMb <= self::MAX_DISK_BUFFER_MB;
	}

	private function getBlockBufferBytes(): int
	{
		return $this->getDiskBufferBytes(self::OPTION_DISK_BLOCK_BUFFER_MB, self::DEFAULT_DISK_BLOCK_BUFFER_MB);
	}

	private function getWarningBufferBytes(): int
	{
		return $this->getDiskBufferBytes(self::OPTION_DISK_WARNING_BUFFER_MB, self::DEFAULT_DISK_WARNING_BUFFER_MB);
	}

	private function getDiskBufferBytes(string $optionName, int $defaultMb): int
	{
		$optionValue = (string)Option::get('bizproc', $optionName, (string)$defaultMb);
		$sizeMb = self::isValidDiskBufferMb($optionValue) ? (int)$optionValue : $defaultMb;

		return $sizeMb * 1024 * 1024;
	}

	public function canAddField(int $storageId): bool
	{
		if ($storageId <= 0)
		{
			return true;
		}

		return StorageFieldTable::getFieldsCountByStorage($storageId) < $this->getMaxFieldsPerStorage();
	}

	/** Kept intentionally: disk limits use the portal quota, but storage table size is still needed for diagnostics. */
	public function getStorageTablesSizeBytes(): int
	{
		if (!\Bitrix\Main\ModuleManager::isModuleInstalled('bitrix24'))
		{
			return 0;
		}

		$connection = Application::getConnection();
		if (!($connection instanceof MysqlCommonConnection))
		{
			return 0;
		}

		foreach (['INNODB_TABLESPACES', 'INNODB_SYS_TABLESPACES'] as $metadataTable)
		{
			$size = $this->fetchSizeBytes(
				$connection,
				$this->getMysqlPerTableSizeSql($connection, $metadataTable)->compile(),
			);

			if ($size !== null)
			{
				return $size;
			}
		}

		return $this->fetchSizeBytes(
			$connection,
			$this->getMysqlInformationSchemaSizeSql($connection)->compile(),
		) ?? 0;
	}

	private function getMysqlPerTableSizeSql(MysqlCommonConnection $connection, string $metadataTable): SqlExpression
	{
		$expression = new SqlExpression(
			"
				SELECT COALESCE(SUM(
					CASE
						WHEN ts.NAME IS NOT NULL
							THEN COALESCE(ts.ALLOCATED_SIZE, ts.FILE_SIZE, 0)
						ELSE
							COALESCE(t.DATA_LENGTH, 0) + COALESCE(t.INDEX_LENGTH, 0)
					END
				), 0) AS SIZE
				FROM ?# t
					LEFT JOIN ?# ts
						ON ts.NAME = CONCAT(t.TABLE_SCHEMA, '/', t.TABLE_NAME)
				WHERE t.TABLE_SCHEMA = ?s
					AND t.ENGINE = 'InnoDB'
					AND t.TABLE_NAME IN (?@)
			",
			'information_schema.tables',
			'information_schema.' . $metadataTable,
			$connection->getDatabase(),
			$this->getStorageTableNames(),
		);
		$expression->setConnection($connection);

		return $expression;
	}

	private function getMysqlInformationSchemaSizeSql(MysqlCommonConnection $connection): SqlExpression
	{
		$expression = new SqlExpression(
			"
				SELECT COALESCE(SUM(
					COALESCE(DATA_LENGTH, 0) + COALESCE(INDEX_LENGTH, 0)
				), 0) AS SIZE
				FROM ?#
				WHERE TABLE_SCHEMA = ?s
					AND ENGINE = 'InnoDB'
					AND TABLE_NAME IN (?@)
			",
			'information_schema.tables',
			$connection->getDatabase(),
			$this->getStorageTableNames(),
		);
		$expression->setConnection($connection);

		return $expression;
	}

	/**
	 * @return list<string>
	 */
	private function getStorageTableNames(): array
	{
		return array_map(
			static fn(string $dataClass): string => $dataClass::getTableName(),
			self::STORAGE_TABLE_NAMES,
		);
	}

	private function fetchSizeBytes(MysqlCommonConnection $connection, string $sql): ?int
	{
		try
		{
			$value = $connection->queryScalar($sql);
		}
		catch (\Throwable)
		{
			return null;
		}

		return (int)($value ?? 0);
	}
}
