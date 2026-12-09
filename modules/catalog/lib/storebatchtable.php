<?php
namespace Bitrix\Catalog;

use Bitrix\Main\Entity\FloatField;
use Bitrix\Main\Entity\ReferenceField;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

/**
 * Class StoreBatchTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_StoreBatch_Query query()
 * @method static EO_StoreBatch_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_StoreBatch_Result getById($id)
 * @method static EO_StoreBatch_Result getList(array $parameters = [])
 * @method static EO_StoreBatch_Entity getEntity()
 * @method static \Bitrix\Catalog\EO_StoreBatch createObject($setDefaultValues = true)
 * @method static \Bitrix\Catalog\EO_StoreBatch_Collection createCollection()
 * @method static \Bitrix\Catalog\EO_StoreBatch wakeUpObject($row)
 * @method static \Bitrix\Catalog\EO_StoreBatch_Collection wakeUpCollection($rows)
 */
class StoreBatchTable extends DataManager
{
	/**
	 * Returns DB table name for entity.
	 *
	 * @return string
	 */
	public static function getTableName(): string
	{
		return 'b_catalog_store_batch';
	}

	/**
	 * Returns entity map definition.
	 *
	 * @return array
	 */
	public static function getMap(): array
	{
		return [
			new IntegerField(
				'ID',
				[
					'primary' => true,
					'autocomplete' => true
				]
			),
			new IntegerField(
				"ELEMENT_ID",
				[
					'required' => true,
				]
			),
			new IntegerField(
				"STORE_ID",
				[
					'required' => true,
				]
			),
			new ReferenceField(
				"STORE",
				\Bitrix\Catalog\StoreTable::class,
				['=this.STORE_ID' => 'ref.ID'],
				['join_type' => 'INNER']
			),
			(new FloatField('AVAILABLE_AMOUNT'))
				->configureDefaultValue(0.00)
			,
			(new FloatField('PURCHASING_PRICE'))
				->configureDefaultValue(0.00)
			,
			(new StringField('PURCHASING_CURRENCY'))
				->configureSize(3)
			,
		];
	}

	/**
	 * Delete unbound exact-zero batches after their product has been deleted.
	 * A single DELETE checks current amounts and bindings without a stale ID list.
	 * The product guard also protects direct calls while the product still exists.
	 * Tiny nonzero amounts and NULL are preserved; ORM delete events are not dispatched.
	 * @internal
	 */
	public static function deleteUnusedByProduct(int $productId): void
	{
		if ($productId <= 0)
		{
			return;
		}

		$connection = self::getEntity()->getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote(self::getTableName());
		$bindingTable = $helper->quote(StoreBatchDocumentElementTable::getTableName());
		$productTable = $helper->quote(ProductTable::getTableName());
		$connection->queryExecute(
			'delete from ' . $table
			. ' where ' . $helper->quote('ELEMENT_ID') . ' = ' . $productId
			. ' and ' . $helper->quote('AVAILABLE_AMOUNT') . ' = 0'
			. ' and not exists (select 1 from ' . $bindingTable
			. ' where ' . $bindingTable . '.' . $helper->quote('PRODUCT_BATCH_ID')
			. ' = ' . $table . '.' . $helper->quote('ID') . ')'
			. ' and not exists (select 1 from ' . $productTable
			. ' where ' . $helper->quote('ID') . ' = ' . $productId . ')'
		);
	}
}
