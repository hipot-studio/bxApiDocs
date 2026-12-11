<?php
namespace Bitrix\BIConnector\Integration\Crm;


class LeadUserField
{
	/**
	 * Event handler for onBIConnectorDataSources event.
	 * Adds a key crm_lead_uf to the second event parameter.
	 * Fills it with data to retrieve information from b_uts_crm_lead table.
	 *
	 * @param \Bitrix\Main\Event $event Event data.
	 *
	 * @return void
	 */
	public static function onBIConnectorDataSources(\Bitrix\Main\Event $event)
	{
		global $USER_FIELD_MANAGER;

		if (!\Bitrix\Main\Loader::includeModule('crm'))
		{
			return;
		}

		$params = $event->getParameters();
		//$manager = $params[0];
		$result = &$params[1];
		$languageId = $params[2];

		$eventTableName = $params[3];
		if (!empty($eventTableName) && $eventTableName !== 'crm_lead_uf')
		{
			return;
		}

		$userFields = $USER_FIELD_MANAGER->getUserFields(\CCrmLead::$sUFEntityID, 0, $languageId);
		$tableName = 'b_uts_crm_lead';
		if (!$userFields && !\Bitrix\Main\Application::getConnection()->isTableExists($tableName))
		{
			// The value storage is created with the first user field: until then the table has no rows.
			$tableName = '(SELECT ID AS VALUE_ID FROM b_crm_lead WHERE 1 = 0)';
		}

		$result['crm_lead_uf'] = [
			'TABLE_NAME' => $tableName,
			'TABLE_ALIAS' => 'LUF',
			'FIELDS' => [
				'LEAD_ID' => [
					'IS_PRIMARY' => 'Y',
					'IS_METRIC' => 'N',
					'FIELD_NAME' => 'LUF.VALUE_ID',
					'FIELD_TYPE' => 'int',
				],
				//b_crm_lead.DATE_MODIFY DATETIME NULL,
				'DATE_MODIFY' => [
					'IS_METRIC' => 'N', // 'Y'
					'FIELD_NAME' => 'L.DATE_MODIFY',
					'FIELD_TYPE' => 'datetime',
					'TABLE_ALIAS' => 'L',
					'JOIN' => 'INNER JOIN b_crm_lead L ON L.ID = LUF.VALUE_ID',
					'LEFT_JOIN' => 'LEFT JOIN b_crm_lead L ON L.ID = LUF.VALUE_ID',
				],
				//b_crm_lead.DATE_CREATE DATETIME NULL,
				'DATE_CREATE' => [
					'IS_METRIC' => 'N', // 'Y'
					'FIELD_NAME' => 'L.DATE_CREATE',
					'FIELD_TYPE' => 'datetime',
					'TABLE_ALIAS' => 'L',
					'JOIN' => 'INNER JOIN b_crm_lead L ON L.ID = LUF.VALUE_ID',
					'LEFT_JOIN' => 'LEFT JOIN b_crm_lead L ON L.ID = LUF.VALUE_ID',
				],
				//b_crm_lead.DATE_CLOSED DATETIME NULL,
				'DATE_CLOSED' => [
					'IS_METRIC' => 'N', // 'Y'
					'FIELD_NAME' => 'L.DATE_CLOSED',
					'FIELD_TYPE' => 'datetime',
					'TABLE_ALIAS' => 'L',
					'JOIN' => 'INNER JOIN b_crm_lead L ON L.ID = LUF.VALUE_ID',
					'LEFT_JOIN' => 'LEFT JOIN b_crm_lead L ON L.ID = LUF.VALUE_ID',
				],
			],
		];
		foreach ($userFields as $userField)
		{
			$result['crm_lead_uf']['FIELDS'][$userField['FIELD_NAME']] = [
				'FIELD_DESCRIPTION' => $userField['EDIT_FORM_LABEL'],
				'IS_METRIC' => 'N',
				'FIELD_NAME' => 'LUF.' . $userField['FIELD_NAME'],
				'FIELD_TYPE' => (
					$userField['MULTIPLE'] === 'N'
					&& \Bitrix\BIConnector\Superset\Config\DatasetSettings::isTypingEnabled()
				) ? $userField['USER_TYPE_ID'] : 'string',
				'CALLBACK' => function($value, $dateFormats) use($userField)
				{
					global $USER_FIELD_MANAGER;

					if (in_array($userField['USER_TYPE_ID'], ['date', 'datetime'], true))
					{
						if ($value === null || $value === '')
						{
							return null;
						}

						$format =
							$userField['USER_TYPE_ID'] === 'date'
								? $dateFormats['date_format_php']
								: $dateFormats['datetime_format_php']
						;

						return \Bitrix\BIConnector\PrettyPrinter::formatUserFieldAsDate($userField, $value, $format);
					}

					if (
						$userField['USER_TYPE_ID'] === \Bitrix\Main\UserField\Types\BooleanType::USER_TYPE_ID
						&& \Bitrix\BIConnector\Superset\Config\DatasetSettings::isTypingEnabled()
					)
					{
						return (bool)$value;
					}

					$cacheKey = serialize($value);
					$cachedResult = \Bitrix\BIConnector\MemoryCache::get($userField['ID'], $cacheKey);
					if (isset($cachedResult))
					{
						return $cachedResult;
					}
					else
					{
						if ($userField['MULTIPLE'] == 'Y')
						{
							$result = $USER_FIELD_MANAGER->onAfterFetch(
								$userField,
								unserialize($value, ['allowed_classes' => \Bitrix\BIConnector\PrettyPrinter::$allowedUnserializeClassesList])
							);
						}
						else
						{
							$result = [$USER_FIELD_MANAGER->onAfterFetch($userField, $value)];
						}

						$localUF = $userField;
						$localUF['VALUE'] = $result;

						$returnResult = \Bitrix\BIConnector\UserField\ProxyUserFieldManager::getText($localUF);
						\Bitrix\BIConnector\MemoryCache::set($userField['ID'], $cacheKey, $returnResult);

						return $returnResult;
					}
				}
			];
		}

		$messages = \Bitrix\Main\Localization\Loc::loadLanguageFile(__FILE__, $languageId);
		$result['crm_lead_uf']['TABLE_DESCRIPTION'] = $messages['CRM_BIC_LEAD_UF_TABLE'] ?: 'crm_lead_uf';
		$result['crm_lead_uf']['TABLE_DESCRIPTION_FULL'] = $messages['CRM_BIC_LEAD_UF_TABLE_DESCRIPTION_FULL_MSGVER_1'] ?? '';
		foreach ($result['crm_lead_uf']['FIELDS'] as $fieldCode => &$fieldInfo)
		{
			if (isset($messages['CRM_BIC_LEAD_UF_FIELD_' . $fieldCode]))
			{
				$fieldInfo['FIELD_DESCRIPTION'] = $messages['CRM_BIC_LEAD_UF_FIELD_' . $fieldCode];
			}

			if (!$fieldInfo['FIELD_DESCRIPTION'])
			{
				$fieldInfo['FIELD_DESCRIPTION'] = $fieldCode;
			}

			if (isset($messages['CRM_BIC_LEAD_UF_FIELD_' . $fieldCode . '_FULL']))
			{
				$fieldInfo['FIELD_DESCRIPTION_FULL'] = !empty($messages['CRM_BIC_LEAD_UF_FIELD_' . $fieldCode . '_FULL']) ? $messages['CRM_BIC_LEAD_UF_FIELD_' . $fieldCode . '_FULL'] : '';
			}
		}
		unset($fieldInfo);
	}
}
