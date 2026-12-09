<?php

namespace Bitrix\Recyclebin\Internals\Models;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\Result;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Entity\DataManager;
use Bitrix\Main\Entity\IntegerField;
use Bitrix\Main\Entity\ReferenceField;
use Bitrix\Main\Entity\StringField;
use Bitrix\Main\Entity\TextField;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\SystemException;
use Bitrix\Main\Text\Emoji;
use Bitrix\Recyclebin\Internals\TildeKeyFilter;

/**
 * Class RecyclebinDataTable
 *
 * @package Bitrix\Recyclebin\Model
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_RecyclebinData_Query query()
 * @method static EO_RecyclebinData_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_RecyclebinData_Result getById($id)
 * @method static EO_RecyclebinData_Result getList(array $parameters = [])
 * @method static EO_RecyclebinData_Entity getEntity()
 * @method static \Bitrix\Recyclebin\Internals\Models\EO_RecyclebinData createObject($setDefaultValues = true)
 * @method static \Bitrix\Recyclebin\Internals\Models\EO_RecyclebinData_Collection createCollection()
 * @method static \Bitrix\Recyclebin\Internals\Models\EO_RecyclebinData wakeUpObject($row)
 * @method static \Bitrix\Recyclebin\Internals\Models\EO_RecyclebinData_Collection wakeUpCollection($rows)
 */
final class RecyclebinDataTable extends DataManager
{
	private const MYSQL_DATA_MAX_LENGTH = 16777215;

	public static function getTableName(): string
	{
		return 'b_recyclebin_data';
	}

	/**
	 * @throws SystemException
	 * @throws ArgumentException
	 */
	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),
			new IntegerField('RECYCLEBIN_ID'),
			new StringField('ACTION'),
			(new TextField('DATA'))
				->addSaveDataModifier([self::class, 'encodeData'])
				->addFetchDataModifier([self::class, 'decodeData']),
			// TextField ignores the binary flag on the way to the database, StringField converts the stream
			(new StringField('DATA_COMPRESSED'))
				->configureNullable()
				->configureBinary(),
			new ReferenceField(
				'RECYCLEBIN',
				RecyclebinTable::class,
				Join::on('this.RECYCLEBIN_ID', 'ref.ID'),
			),
		];
	}

	public static function encodeData(string $data): string
	{
		if ($data === '')
		{
			return '';
		}

		if (
			str_contains($data, "\0")
			|| preg_match('//u', $data) !== 1
			|| str_starts_with($data, 'BXRB')
			|| Emoji::decode(Emoji::encode($data)) !== $data
		)
		{
			$data = 'BXRB2:' . base64_encode($data);
		}
		else
		{
			$data = 'BXRB3:' . Emoji::encode($data);
		}

		if (
			strlen($data) > self::MYSQL_DATA_MAX_LENGTH
			&& self::getEntity()->getConnection()->getType() === 'mysql'
		)
		{
			throw new SystemException('Recyclebin data exceeds the MySQL storage limit.');
		}

		return $data;
	}

	public static function decodeData(string $data): string
	{
		if (str_starts_with($data, 'BXRB3:'))
		{
			$data = substr($data, 6);

			return Emoji::decode($data) ?? $data;
		}

		if (str_starts_with($data, 'BXRB2:'))
		{
			$decoded = base64_decode(substr($data, 6), true);
			if ($decoded === false)
			{
				AddMessage2Log('Invalid BXRB2 base64 encoding in recyclebin data.', 'recyclebin');

				return '';
			}

			return $decoded;
		}

		return TildeKeyFilter::filter(self::decodeLegacyData($data));
	}

	public static function decodeLegacyData(string $data): string
	{
		if (str_starts_with($data, 'BXRB1:'))
		{
			$data = base64_decode(substr($data, 6), true);
			if ($data === false)
			{
				throw new SystemException('Invalid recyclebin data encoding.');
			}
		}

		return Emoji::decode($data) ?? $data;
	}

	/**
	 * @throws SqlQueryException
	 * @throws SystemException
	 * @throws ArgumentException
	 */
	public static function deleteByRecyclebinId(mixed $recyclebinId): Result
	{
		$connection = self::getEntity()->getConnection();
		$sql = "DELETE FROM " . self::getTableName() . " WHERE RECYCLEBIN_ID = " . (int)$recyclebinId;

		return $connection->query($sql);
	}
}
