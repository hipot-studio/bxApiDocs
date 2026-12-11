<?php
namespace Bitrix\BIConnector\Integration\Crm;

use Bitrix\BIConnector\DataSource\FieldKind;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;

class LeadStatusHistory
{
	/**
	 * Event handler for onBIConnectorDataSources event.
	 * Adds a key crm_lead_status_history to the second event parameter.
	 * Fills it with data to retrieve information from b_crm_lead_status_history table.
	 *
	 * @param \Bitrix\Main\Event $event Event data.
	 *
	 * @return void
	 */
	public static function onBIConnectorDataSources(\Bitrix\Main\Event $event)
	{
		if (!\Bitrix\Main\Loader::includeModule('crm'))
		{
			return;
		}

		$params = $event->getParameters();
		$manager = $params[0];
		$result = &$params[1];
		$languageId = $params[2];

		$eventTableName = $params[3];
		if (!empty($eventTableName) && $eventTableName !== 'crm_lead_status_history')
		{
			return;
		}

		$connection = $manager->getDatabaseConnection();
		/** @var \Bitrix\Main\DB\SqlHelper&\Bitrix\BIConnector\DB\BiSqlHelperInterface $helper */
		$helper = $connection->getSqlHelper();
		$hasCategoryId = false;
		foreach ($connection->getTableFields('b_crm_lead_status_history') as $field)
		{
			if (strtoupper($field->getName()) === 'CATEGORY_ID')
			{
				$hasCategoryId = true;
				break;
			}
		}
		$leadCategoriesEnabled = class_exists(\Bitrix\Main\Config\Feature::class)
			&& class_exists(\Bitrix\Crm\Feature\LeadCategories::class)
			&& \Bitrix\Main\Config\Feature::isEnabled(\Bitrix\Crm\Feature\LeadCategories::class);
		$hasLeadCategoryFields = $hasCategoryId && $leadCategoriesEnabled;

		$statusJoin = 'INNER JOIN b_crm_status S ON S.ENTITY_ID = \'STATUS\' and S.STATUS_ID = LSH.STATUS_ID';
		$statusLeftJoin = 'LEFT JOIN b_crm_status S ON S.ENTITY_ID = \'STATUS\' and S.STATUS_ID = LSH.STATUS_ID';
		if ($hasLeadCategoryFields)
		{
			$statusEntityId = 'CASE WHEN LSH.CATEGORY_ID = 0 THEN \'STATUS\' ELSE '
				. $helper->getConcatFunction(
					"'LEAD_STAGE_'",
					$helper->castNumericToChar('LSH.CATEGORY_ID'),
				) . ' END';
			$statusJoin = 'LEFT JOIN b_crm_status S ON S.ENTITY_ID = ' . $statusEntityId
				. ' and S.STATUS_ID = LSH.STATUS_ID';
			$statusLeftJoin = $statusJoin;
		}

		$statusSemanticsForSql = [];
		$statusSemantics = \Bitrix\Crm\PhaseSemantics::getAllDescriptions();
		foreach ($statusSemantics as $id => $value)
		{
			if ($id)
			{
				$statusSemanticsForSql[] = 'when #FIELD_NAME# = \'' . $helper->forSql($id) . '\' then \'' . $helper->forSql($value) . '\'';
			}
			else
			{
				$statusSemanticsForSql[] = 'when #FIELD_NAME# is null or #FIELD_NAME# = \'\' then \'' . $helper->forSql($value) . '\'';
			}
		}
		$statusSemanticsSql = 'case ' . implode("\n", $statusSemanticsForSql) . ' else null end';

		//CREATE TABLE b_crm_lead_status_history
		$result['crm_lead_status_history'] = [
			'TABLE_NAME' => 'b_crm_lead_status_history',
			'TABLE_ALIAS' => 'LSH',
			'FIELDS' => [
				//ID INT(1) UNSIGNED NOT NULL AUTO_INCREMENT,
				'ID' => [
					'IS_PRIMARY' => 'Y',
					'IS_METRIC' => 'N', // 'Y'
					'FIELD_NAME' => 'LSH.ID',
					'FIELD_TYPE' => 'int',
				],
				//TYPE_ID INT(1) UNSIGNED NOT NULL,
				'TYPE_ID' => [
					'IS_METRIC' => 'N', // 'Y'
					'FIELD_NAME' => 'LSH.TYPE_ID',
					'FIELD_TYPE' => 'int',
					FieldKind::KEY_KIND => FieldKind::DICTIONARY,
				],
				//OWNER_ID INT(1) UNSIGNED NOT NULL,
				'LEAD_ID' => [
					'IS_METRIC' => 'N', // 'Y'
					'FIELD_NAME' => 'LSH.OWNER_ID',
					'FIELD_TYPE' => 'int',
				],
				//CREATED_TIME DATETIME NOT NULL,
				'DATE_CREATE' => [
					'IS_METRIC' => 'N', // 'Y'
					'FIELD_NAME' => 'LSH.CREATED_TIME',
					'FIELD_TYPE' => 'datetime',
				],
				//TODO:CREATED_DATE DATE NULL,
				//TODO:PERIOD_YEAR INT(1) UNSIGNED NOT NULL,
				//TODO:PERIOD_QUARTER INT(1) UNSIGNED NOT NULL,
				//TODO:PERIOD_MONTH INT(1) UNSIGNED NOT NULL,
				//RESPONSIBLE_ID INT(1) UNSIGNED NOT NULL,
				'ASSIGNED_BY_ID' => [
					'IS_METRIC' => 'N', // 'Y'
					'FIELD_NAME' => 'LSH.RESPONSIBLE_ID',
					'FIELD_TYPE' => 'int',
					FieldKind::KEY_KIND => FieldKind::EMPLOYEE,
				],
				'ASSIGNED_BY_NAME' => [
					'IS_METRIC' => 'N', // 'Y'
					'FIELD_NAME' => 'CASE WHEN LSH.RESPONSIBLE_ID is null THEN null ELSE concat_ws(\' \', nullif(UR.NAME, \'\'), nullif(UR.LAST_NAME, \'\')) END',
					'FIELD_TYPE' => 'string',
					FieldKind::KEY_KIND => FieldKind::EMPLOYEE,
					FieldKind::KEY_PERSON_FORMAT => FieldKind::PERSON_FORMAT_NAME,
					'TABLE_ALIAS' => 'UR',
					'JOIN' => 'INNER JOIN b_user UR ON UR.ID = LSH.RESPONSIBLE_ID',
					'LEFT_JOIN' => 'LEFT JOIN b_user UR ON UR.ID = LSH.RESPONSIBLE_ID',
				],
				'ASSIGNED_BY' => [
					'IS_METRIC' => 'N', // 'Y'
					'FIELD_NAME' => 'CASE WHEN LSH.RESPONSIBLE_ID is null THEN null ELSE concat_ws(\' \', ' . $helper->getConcatFunction("'['", 'LSH.RESPONSIBLE_ID', "']'") . ', nullif(UR.NAME, \'\'), nullif(UR.LAST_NAME, \'\')) END',
					'FIELD_TYPE' => 'string',
					FieldKind::KEY_KIND => FieldKind::EMPLOYEE,
					FieldKind::KEY_PERSON_FORMAT => FieldKind::PERSON_FORMAT_ID_NAME,
					'TABLE_ALIAS' => 'UR',
					'JOIN' => 'INNER JOIN b_user UR ON UR.ID = LSH.RESPONSIBLE_ID',
					'LEFT_JOIN' => 'LEFT JOIN b_user UR ON UR.ID = LSH.RESPONSIBLE_ID',
				],
				'ASSIGNED_BY_DEPARTMENT' => [
					'IS_METRIC' => 'N', // 'Y'
					'FIELD_NAME' => 'DR.VALUE_STR',
					'FIELD_TYPE' => 'string',
					FieldKind::KEY_KIND => FieldKind::DEPARTMENT,
					FieldKind::KEY_OWNER => 'ASSIGNED_BY_ID',
					'TABLE_ALIAS' => 'DR',
					'JOIN' => 'INNER JOIN b_biconnector_dictionary_data DR ON DR.DICTIONARY_ID = ' . \Bitrix\BIConnector\Dictionary::USER_DEPARTMENT . ' AND DR.VALUE_ID = LSH.RESPONSIBLE_ID',
					'LEFT_JOIN' => 'LEFT JOIN b_biconnector_dictionary_data DR ON DR.DICTIONARY_ID = ' . \Bitrix\BIConnector\Dictionary::USER_DEPARTMENT . ' AND DR.VALUE_ID = LSH.RESPONSIBLE_ID',
				],
				//STATUS_SEMANTIC_ID VARCHAR(3) NULL,
				'STATUS_SEMANTIC_ID' => [
					'IS_METRIC' => 'N', // 'Y'
					'FIELD_NAME' => 'LSH.STATUS_SEMANTIC_ID',
					'FIELD_TYPE' => 'string',
				],
				'STATUS_SEMANTIC' => [
					'IS_METRIC' => 'N', // 'Y'
					'FIELD_NAME' => str_replace('#FIELD_NAME#', 'STATUS_SEMANTIC_ID', $statusSemanticsSql),
					'FIELD_TYPE' => 'string',
				],
				//STATUS_ID VARCHAR(50) NULL,
				'STATUS_ID' => [
					'IS_METRIC' => 'N', // 'Y'
					'FIELD_NAME' => 'LSH.STATUS_ID',
					'FIELD_TYPE' => 'string',
					FieldKind::KEY_KIND => FieldKind::DICTIONARY,
				],
				'STATUS_NAME' => [
					'IS_METRIC' => 'N', // 'Y'
					'FIELD_NAME' => 'S.NAME',
					'FIELD_TYPE' => 'string',
					'TABLE_ALIAS' => 'S',
					'JOIN' => $statusJoin,
					'LEFT_JOIN' => $statusLeftJoin,
				],
				'STATUS' => [
					'IS_METRIC' => 'N', // 'Y'
					'FIELD_NAME' => 'CASE WHEN LSH.STATUS_ID is null THEN null ELSE concat_ws(\' \', ' . $helper->getConcatFunction("'['", 'LSH.STATUS_ID', "']'") . ', nullif(S.NAME, \'\')) END',
					'FIELD_TYPE' => 'string',
					'TABLE_ALIAS' => 'S',
					'JOIN' => $statusJoin,
					'LEFT_JOIN' => $statusLeftJoin,
				],
				//TODO:IS_IN_WORK CHAR(1) NULL,
				//TODO:IS_JUNK CHAR(1) NULL,
			],
		];

		if ($hasCategoryId && !$leadCategoriesEnabled)
		{
			$result['crm_lead_status_history']['FILTER'] = ['=CATEGORY_ID' => 0];
			$result['crm_lead_status_history']['FILTER_FIELDS'] = [
				'CATEGORY_ID' => [
					'FIELD_NAME' => 'LSH.CATEGORY_ID',
					'FIELD_TYPE' => 'int',
				],
			];
		}

		if ($hasLeadCategoryFields)
		{
			$defaultCategoryName = $helper->forSql(static::getDefaultLeadCategoryName($languageId));
			$categoryName = 'CASE WHEN LSH.CATEGORY_ID = 0 THEN \'' . $defaultCategoryName . '\' '
				. 'ELSE nullif(LC.NAME, \'\') END';
			$categoryJoin = 'LEFT JOIN b_crm_item_category LC ON LC.ID = LSH.CATEGORY_ID AND LC.ENTITY_TYPE_ID = '
				. \CCrmOwnerType::Lead;
			$result['crm_lead_status_history']['FIELDS'] = array_merge(
				$result['crm_lead_status_history']['FIELDS'],
				[
					'CATEGORY_ID' => [
						'IS_METRIC' => 'N',
						'FIELD_NAME' => 'LSH.CATEGORY_ID',
						'FIELD_TYPE' => 'int',
					],
					'CATEGORY_NAME' => [
						'IS_METRIC' => 'N',
						'FIELD_NAME' => 'CASE WHEN LSH.CATEGORY_ID is null THEN null ELSE ' . $categoryName . ' END',
						'FIELD_TYPE' => 'string',
						'TABLE_ALIAS' => 'LC',
						'JOIN' => $categoryJoin,
						'LEFT_JOIN' => $categoryJoin,
					],
					'CATEGORY' => [
						'IS_METRIC' => 'N',
						'FIELD_NAME' => 'CASE WHEN LSH.CATEGORY_ID is null THEN null ELSE concat_ws(\' \', '
							. $helper->getConcatFunction("'['", 'LSH.CATEGORY_ID', "']'") . ', ' . $categoryName . ') END',
						'FIELD_TYPE' => 'string',
						'TABLE_ALIAS' => 'LC',
						'JOIN' => $categoryJoin,
						'LEFT_JOIN' => $categoryJoin,
					],
				],
			);
		}

		if (\Bitrix\BIConnector\DictionaryManager::isAvailable(\Bitrix\BIConnector\Dictionary::USER_DEPARTMENT))
		{
			$result['crm_lead_status_history']['DICTIONARY'] = [
				\Bitrix\BIConnector\Dictionary::USER_DEPARTMENT,
			];
		}
		else
		{
			unset($result['crm_lead_status_history']['ASSIGNED_BY_DEPARTMENT']);
		}

		$messages = Loc::loadLanguageFile(__FILE__, $languageId);
		$result['crm_lead_status_history']['TABLE_DESCRIPTION'] = $messages['CRM_BIC_LSH_TABLE'] ?: 'crm_lead_status_history';
		$result['crm_lead_status_history']['TABLE_DESCRIPTION_FULL'] = $messages['CRM_BIC_LSH_TABLE_DESCRIPTION_FULL_MSGVER_1'] ?? '';
		foreach ($result['crm_lead_status_history']['FIELDS'] as $fieldCode => &$fieldInfo)
		{
			$fieldInfo['FIELD_DESCRIPTION'] = !empty($messages['CRM_BIC_LSH_FIELD_' . $fieldCode]) ? $messages['CRM_BIC_LSH_FIELD_' . $fieldCode] : $fieldCode;
			if (!$fieldInfo['FIELD_DESCRIPTION'])
			{
				$fieldInfo['FIELD_DESCRIPTION'] = $fieldCode;
			}

			$fieldInfo['FIELD_DESCRIPTION_FULL'] = !empty($messages['CRM_BIC_LSH_FIELD_' . $fieldCode . '_FULL']) ? $messages['CRM_BIC_LSH_FIELD_' . $fieldCode . '_FULL'] : '';
		}
		unset($fieldInfo);
	}

	private static function getDefaultLeadCategoryName(string $languageId): string
	{
		$name = Option::get('crm', 'default_lead_category_name', '', '');
		if ($name !== '')
		{
			return $name;
		}

		$languageFile = $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/crm/lib/Service/Localization.php';
		$messages = Loc::loadLanguageFile($languageFile, $languageId);
		$name = $messages['CRM_TYPE_CATEGORY_DEFAULT_NAME'] ?? '';
		if ($name === '')
		{
			$messages = Loc::loadLanguageFile($languageFile, 'en');
			$name = $messages['CRM_TYPE_CATEGORY_DEFAULT_NAME'] ?? '';
		}

		return $name;
	}
}
