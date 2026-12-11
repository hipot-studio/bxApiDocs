<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

/**
 * The field of the type of the owner for a key of a polymorphic table: OWNER_ID of an activity may point to a deal,
 * a lead or a contact, and OWNER_TYPE_ID tells which. A link on such a key needs a rule of rows on the field of the
 * type, the window of a link hints about it. The pairs are listed: the tables of the product that keep the rows of
 * several types of owner are few and known.
 */
final class OwnerTypeFieldResolver
{
	/**
	 * Table code => key field => the field of the type of its owner.
	 *
	 * @var array<string, array<string, string>>
	 */
	private const OWNER_TYPE_FIELDS = [
		'crm_activity' => ['OWNER_ID' => 'OWNER_TYPE_ID'],
		'crm_activity_relation' => ['OWNER_ID' => 'OWNER_TYPE_ID'],
		'crm_address' => [
			'ENTITY_ID' => 'ENTITY_TYPE_ID',
			'ANCHOR_ID' => 'ANCHOR_TYPE_ID',
		],
		'crm_bank_detail' => ['ENTITY_ID' => 'ENTITY_TYPE_ID'],
		'crm_entity_contact' => ['ENTITY_ID' => 'ENTITY_TYPE_ID'],
		'crm_entity_relation' => [
			'SRC_ENTITY_ID' => 'SRC_ENTITY_TYPE_ID',
			'DST_ENTITY_ID' => 'DST_ENTITY_TYPE_ID',
		],
		'crm_entity_stage_history' => ['OWNER_ID' => 'OWNER_TYPE_ID'],
		'crm_last_communication' => ['ENTITY_ID' => 'ENTITY_TYPE_ID'],
		'crm_requisite' => ['ENTITY_ID' => 'ENTITY_TYPE_ID'],
		'telephony_call' => ['CRM_ENTITY_ID' => 'CRM_ENTITY_TYPE'],
	];

	/**
	 * @param string $tableCode
	 * @param string $fieldCode
	 * @param string[] $fieldCodes Every field of the table.
	 *
	 * @return string|null The code of the field of the type, one of $fieldCodes; null - the key is not polymorphic.
	 */
	public static function resolve(string $tableCode, string $fieldCode, array $fieldCodes): ?string
	{
		$typeField = self::OWNER_TYPE_FIELDS[$tableCode][$fieldCode] ?? null;

		return $typeField !== null && in_array($typeField, $fieldCodes, true) ? $typeField : null;
	}
}
