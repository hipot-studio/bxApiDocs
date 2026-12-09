<?php

namespace Bitrix\Recyclebin\Internals;

use Bitrix\Main\DB\Connection;
use Bitrix\Main\ORM\Data\AddResult;
use Bitrix\Main\Result;
use Bitrix\Main\NotSupportedException;
use Bitrix\Main\SystemException;
use Bitrix\Recyclebin\Internals\Models\RecyclebinDataTable;

/**
 * Rows of b_recyclebin_data in both storage formats. A row is compressed when DATA_COMPRESSED holds
 * a stream: the payload is the zlib stream there, with BXRC1: for new rows, and DATA is empty.
 * Otherwise the payload is in DATA.
 */
final class DataStorage
{
	private const CHUNK_SIZE = 500;
	private const FIRST_PORTION_ROWS = 10;
	private const MAX_PORTION_ROWS = 500;
	private const PORTION_GROWTH = 4;

	/**
	 * Stored bytes one query of iterateRows() reads on average: the size of the largest payload the column
	 * used to hold.
	 */
	public const READ_BYTES_LIMIT = 16 * 1024 * 1024;

	/** @var \WeakMap<Connection, bool>|null */
	private static ?\WeakMap $sqlSha256Support = null;

	public static function add(int $recyclebinId, string $action, string $payload): AddResult
	{
		return RecyclebinDataTable::add(
			[
				'RECYCLEBIN_ID' => $recyclebinId,
				'ACTION' => $action,
			]
			+ self::makePayloadFields($payload),
		);
	}

	/**
	 * Replaces the payload of the action of the record or adds it when the record has none.
	 */
	public static function set(int $recyclebinId, string $action, string $payload): Result
	{
		$row = RecyclebinDataTable::getList([
			'select' => ['ID'],
			'filter' => [
				'=RECYCLEBIN_ID' => $recyclebinId,
				'=ACTION' => $action,
			],
			'order' => ['ID' => 'ASC'],
			'limit' => 1,
		])->fetch();

		if (!$row)
		{
			return self::add($recyclebinId, $action, $payload);
		}

		return RecyclebinDataTable::update($row['ID'], self::makePayloadFields($payload));
	}

	/**
	 * Returns the rows of the records with the payload in DATA whatever the format. All the rows are
	 * in memory at once: it is for a record or a few, a larger set is read by iterateRows().
	 *
	 * @param int[] $recyclebinIds
	 *
	 * @return array<int, array{ID: int, RECYCLEBIN_ID: int, ACTION: string, DATA: string}>
	 */
	public static function getRows(array $recyclebinIds, ?string $action = null): array
	{
		return iterator_to_array(self::iterateRows($recyclebinIds, $action), false);
	}

	/**
	 * Yields the rows of the records one by one with the payload in DATA whatever the format.
	 * The records go by ascending id in chunks, the rows of a chunk by ascending ID; a payload is read once
	 * and unpacked only when its row is yielded.
	 *
	 * The rows of a record are read by one query. Those of several records are read in portions of rows:
	 * the stored bytes of a portion tell how many rows the next one takes to read about $bytesLimit, so the
	 * limit holds on average, and a portion of rows larger than the previous ones may run over it.
	 *
	 * @param int[] $recyclebinIds
	 *
	 * @return \Generator<int, array{ID: int, RECYCLEBIN_ID: int, ACTION: string, DATA: string}> Rows by their ID.
	 */
	public static function iterateRows(
		array $recyclebinIds,
		?string $action = null,
		int $bytesLimit = self::READ_BYTES_LIMIT,
	): \Generator
	{
		$recyclebinIds = array_values(array_unique(array_filter(
			array_map('intval', $recyclebinIds),
			static fn (int $id): bool => $id > 0,
		)));
		sort($recyclebinIds);

		$actionFilter = $action === null ? [] : ['=ACTION' => $action];

		if (count($recyclebinIds) === 1)
		{
			yield from self::readPortion(['=RECYCLEBIN_ID' => $recyclebinIds[0]] + $actionFilter);

			return;
		}

		$portionRows = self::FIRST_PORTION_ROWS;
		foreach (array_chunk($recyclebinIds, self::CHUNK_SIZE) as $chunk)
		{
			$lastId = 0;
			do
			{
				[$rows, $bytes, $lastId] = yield from self::readPortion(
					['@RECYCLEBIN_ID' => $chunk, '>ID' => $lastId] + $actionFilter,
					$portionRows,
				);

				$isChunkRead = $rows < $portionRows;
				if ($rows > 0)
				{
					$portionRows = self::getNextPortionRows($rows, $bytes, $portionRows, $bytesLimit);
				}
			}
			while (!$isChunkRead);
		}
	}

	/**
	 * @return \Generator<int, array{ID: int, RECYCLEBIN_ID: int, ACTION: string, DATA: string}, mixed, int[]>
	 *     Rows by their ID. Returns the number of the rows read, their stored bytes and the last ID.
	 */
	private static function readPortion(array $filter, ?int $limit = null): \Generator
	{
		$rows = 0;
		$bytes = 0;
		$lastId = 0;
		$result = RecyclebinDataTable::getList([
			'select' => ['ID', 'RECYCLEBIN_ID', 'ACTION', 'DATA', 'DATA_COMPRESSED'],
			'filter' => $filter,
			'order' => ['ID' => 'ASC'],
			'limit' => $limit,
		]);
		while ($row = $result->fetch())
		{
			$compressed = (string)($row['DATA_COMPRESSED'] ?? '');
			$rows++;
			$bytes += $compressed !== '' ? strlen($compressed) : strlen((string)$row['DATA']);
			$lastId = (int)$row['ID'];

			yield (int)$row['ID'] => [
				'ID' => $row['ID'],
				'RECYCLEBIN_ID' => $row['RECYCLEBIN_ID'],
				'ACTION' => $row['ACTION'],
				'DATA' => self::readPayload($row),
			];
		}

		return [$rows, $bytes, $lastId];
	}

	/**
	 * The next portion takes the rows the average size of the last one fits into the limit, but grows not more
	 * than PORTION_GROWTH times: a few small rows do not make a huge portion of large ones.
	 */
	private static function getNextPortionRows(int $rows, int $bytes, int $portionRows, int $bytesLimit): int
	{
		$fittingRows = (int)floor($bytesLimit * $rows / max($bytes, 1));

		return max(1, min($fittingRows, $portionRows * self::PORTION_GROWTH, self::MAX_PORTION_ROWS));
	}

	/**
	 * Returns the payload of a legacy row, null when the row is compressed or gone.
	 */
	public static function getLegacyPayload(int $id): ?string
	{
		$row = RecyclebinDataTable::getList([
			'select' => ['DATA'],
			'filter' => [
				'=ID' => $id,
				'=DATA_COMPRESSED' => null,
			],
		])->fetch();

		return $row ? (string)$row['DATA'] : null;
	}

	/**
	 * Moves the payload of a legacy row into DATA_COMPRESSED.
	 *
	 * Re-reads the raw DATA from the database without ORM modifiers and checks DATA_COMPRESSED IS NULL.
	 * An optional payload passed as a hint does not prevent re-reading or verification.
	 * The row is updated using the server byte length and SHA-256 of DATA and DATA_COMPRESSED IS NULL.
	 *
	 * @param int $id The row ID.
	 * @param string|null $payload Optional payload hint.
	 *
	 * @return bool Whether the row has been changed.
	 */
	public static function compressLegacyRow(int $id, ?string $payload = null): bool
	{
		$connection = RecyclebinDataTable::getEntity()->getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$tableName = $sqlHelper->quote(RecyclebinDataTable::getTableName());

		$connectionType = $connection->getType();
		$dataColumn = $sqlHelper->quote('DATA');
		$compressedColumn = $sqlHelper->quote('DATA_COMPRESSED');
		$idColumn = $sqlHelper->quote('ID');
		if (!self::isSqlSha256Supported($connection))
		{
			DataCompressionDiagnostics::logFailure(
				$id,
				new NotSupportedException('SQL SHA-256 is unavailable.'),
				$connectionType,
				null,
				null,
			);

			return false;
		}

		if ($connectionType === 'mysql')
		{
			$lengthExpression = 'LENGTH(' . $dataColumn . ')';
			$hashExpression = 'SHA2(' . $dataColumn . ', 256)';
		}
		else
		{
			$lengthExpression = 'OCTET_LENGTH(' . $dataColumn . ')';
			$hashExpression = 'encode(digest(' . $dataColumn . ", 'sha256'), 'hex')";
		}

		$sql = 'SELECT ' . $dataColumn . ', ' . $compressedColumn
			. ', ' . $lengthExpression . ' AS ' . $sqlHelper->quote('DATA_LENGTH')
			. ', ' . $hashExpression . ' AS ' . $sqlHelper->quote('DATA_HASH')
			. ' FROM ' . $tableName . ' WHERE ' . $idColumn . ' = ' . $id
			. ' AND ' . $compressedColumn . ' IS NULL';
		$row = $connection->query($sql)->fetch();
		if (!$row || !empty($row['DATA_COMPRESSED']))
		{
			return false;
		}

		$rawData = (string)$row['DATA'];
		$length = $row['DATA_LENGTH'] ?? null;
		$fingerprint = $row['DATA_HASH'] ?? null;
		if (
			(!is_int($length) && !is_string($length))
			|| preg_match('/\A(?:0|[1-9][0-9]*)\z/', (string)$length) !== 1
			|| (string)(int)$length !== (string)$length
			|| !is_string($fingerprint)
			|| preg_match('/\A[0-9a-f]{64}\z/', $fingerprint) !== 1
		)
		{
			DataCompressionDiagnostics::logFailure(
				$id,
				new \UnexpectedValueException('Invalid recyclebin data fingerprint.'),
				$connectionType,
				$rawData,
				null,
			);

			return false;
		}

		$decoded = null;
		$isMarked = str_starts_with($rawData, 'BXRB2:') || str_starts_with($rawData, 'BXRB3:');
		try
		{
			if (str_starts_with($rawData, 'BXRB2:'))
			{
				$decoded = base64_decode(substr($rawData, 6), true);
				if ($decoded === false)
				{
					$decoded = null;

					throw new SystemException('Invalid recyclebin data encoding.');
				}
			}
			else
			{
				$decoded = $isMarked
					? RecyclebinDataTable::decodeData($rawData)
					: RecyclebinDataTable::decodeLegacyData($rawData);
			}
		}
		catch (\Throwable $exception)
		{
			DataCompressionDiagnostics::logFailure($id, $exception, $connectionType, $rawData, $decoded);

			return false;
		}

		$cleanPayload = $decoded;
		if (!$isMarked)
		{
			$isRefused = false;
			$cleanPayload = TildeKeyFilter::filter($decoded, $isRefused);
			if ($isRefused)
			{
				return false;
			}
		}

		if ($payload !== null && $payload !== $cleanPayload)
		{
			return false;
		}

		if (!function_exists('gzcompress') || !DataCodec::canEncode($cleanPayload))
		{
			return false;
		}

		$compressed = DataCodec::encode($cleanPayload);
		if ($compressed === null)
		{
			return false;
		}

		$updateSql = 'UPDATE ' . $tableName
			. ' SET ' . $compressedColumn . ' = ' . $sqlHelper->convertToDbBinary('BXRC1:' . $compressed)
			. ', ' . $dataColumn . ' = ' . $sqlHelper->convertToDbText('')
			. ' WHERE ' . $idColumn . ' = ' . $id
			. ' AND ' . $compressedColumn . ' IS NULL'
			. ' AND ' . $lengthExpression . ' = ' . (int)$length
			. ' AND ' . $hashExpression . ' = ' . $sqlHelper->convertToDbText($fingerprint);

		$connection->queryExecute($updateSql);

		return $connection->getAffectedRowsCount() > 0;
	}

	/**
	 * The answer, the negative one too, is kept for the connection object until the end of the process:
	 * a step of the stepper moves hundreds of rows.
	 */
	private static function isSqlSha256Supported(Connection $connection): bool
	{
		self::$sqlSha256Support ??= new \WeakMap();
		if (!isset(self::$sqlSha256Support[$connection]))
		{
			self::$sqlSha256Support[$connection] = self::probeSqlSha256($connection);
		}

		return self::$sqlSha256Support[$connection];
	}

	/**
	 * MySQL has SHA2() only when it is built with SSL, PostgreSQL has digest() with the pgcrypto extension.
	 */
	private static function probeSqlSha256(Connection $connection): bool
	{
		$connectionType = $connection->getType();
		if ($connectionType === 'mysql')
		{
			$capabilitySql = "SELECT SHA2('', 256)";
		}
		elseif (
			$connectionType === 'pgsql'
			&& $connection->queryScalar("SELECT to_regprocedure('digest(text,text)')") !== null
		)
		{
			$capabilitySql = "SELECT encode(digest('', 'sha256'), 'hex')";
		}
		else
		{
			return false;
		}

		return $connection->queryScalar($capabilitySql) === hash('sha256', '');
	}

	/**
	 * A payload over the limit of the codec or one zlib has failed to compress goes to DATA, as it did
	 * before the compression.
	 */
	private static function makePayloadFields(string $payload): array
	{
		$compressed =
			DataCodec::isCompressionEnabled() && DataCodec::canEncode($payload)
				? DataCodec::encode($payload)
				: null
		;
		if ($compressed !== null)
		{
			return [
				'DATA' => '',
				'DATA_COMPRESSED' => 'BXRC1:' . $compressed,
			];
		}

		return [
			'DATA' => $payload,
			'DATA_COMPRESSED' => null,
		];
	}

	/**
	 * DATA has already passed the decoding and, for legacy rows, filtering in the fetch of the ORM.
	 *
	 * The PostgreSQL driver unescapes every bytea value it fetches and turns NULL into an empty string,
	 * so an empty DATA_COMPRESSED tells a legacy row as well: a zlib stream is never empty.
	 */
	private static function readPayload(array $row): string
	{
		$compressed = (string)($row['DATA_COMPRESSED'] ?? '');
		if ($compressed !== '')
		{
			if (str_starts_with($compressed, 'BXRC1:'))
			{
				return DataCodec::decode(substr($compressed, 6));
			}

			return TildeKeyFilter::filter(DataCodec::decode($compressed));
		}

		return (string)$row['DATA'];
	}
}
