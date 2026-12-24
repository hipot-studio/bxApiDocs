<?php
namespace Bitrix\Location\Repository\Format;

use Bitrix\Location\Common\LanguageId;
use Bitrix\Location\Entity\Address\FieldType;
use Bitrix\Location\Entity\Format\TemplateType;
use \Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

class DataCollection
{
	/**
	 * @param string $languageId
	 * @return array|array[]
	 */
	public static function getAll(string $languageId): array
	{
		// Loc builds the lang file path from the language id, so an invalid id must not reach it
		if (!LanguageId::isValid($languageId))
		{
			$languageId = '';
		}

		return [
			'RU' => [
				'name' => self::getMessage('LOCATION_REPO_FRMT_RUS_NAME', $languageId),
				'description' => self::getMessage('LOCATION_REPO_FRMT_RUS_DESCR', $languageId),
				'delimiter' => ', ',
				'sort' => 100,
				'templateCollection' => [
					TemplateType::DEFAULT =>
						'["#S#",[ADDRESS_LINE_1:N,ADDRESS_LINE_2,LOCALITY,ADM_LEVEL_2,ADM_LEVEL_1,COUNTRY,POSTAL_CODE]]',
					TemplateType::AUTOCOMPLETE => '[", ",[LOCALITY,ADDRESS_LINE_1,ADDRESS_LINE_2]]',
					TemplateType::ADDRESS_LINE_1 => '[", ",[STREET,BUILDING]]',
				],
				'code' => 'RU',
				'fieldForUnRecognized' => FieldType::ADDRESS_LINE_2,
				'fieldCollection' => [
					[
						'sort' => 600,
						'type' => FieldType::ADDRESS_LINE_2,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADDR_2', $languageId),
						'description' => ''
					],
					[
						'sort' => 500,
						'type' => FieldType::ADDRESS_LINE_1,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADDR_1', $languageId),
						'description' => ''
					],
					[
						'sort' => 400,
						'type' => FieldType::LOCALITY,
						'name' => self::getMessage('LOCATION_REPO_FRMT_LOCALITY', $languageId),
						'description' => ''
					],
					[
						'sort' => 350,
						'type' => FieldType::ADM_LEVEL_2,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADM_LEVEL_2', $languageId),
						'description' =>''
					],
					[
						'sort' => 300,
						'type' => FieldType::ADM_LEVEL_1,
						'name' => self::getMessage('LOCATION_REPO_FRMT_REGION', $languageId),
						'description' =>''
					],
					[
						'sort' => 200,
						'type' => FieldType::COUNTRY,
						'name' => self::getMessage('LOCATION_REPO_FRMT_COUNTRY', $languageId),
						'description' => ''
					],
					[
						'sort' => 100,
						'type' => FieldType::POSTAL_CODE,
						'name' => self::getMessage('LOCATION_REPO_FRMT_POSTAL_CODE', $languageId),
						'description' => ''
					]
				]
			],
			'EU' => [
				'name' => self::getMessage('LOCATION_REPO_FRMT_EU_NAME', $languageId),
				'description' => self::getMessage('LOCATION_REPO_FRMT_EU_DESCR', $languageId),
				'delimiter' => ' ',
				'sort' => 200,
				'templateCollection' => [
					TemplateType::DEFAULT =>
						'["#S#",[ADDRESS_LINE_1:N,ADDRESS_LINE_2,[" ",[POSTAL_CODE,LOCALITY,ADM_LEVEL_2,'
						. 'ADM_LEVEL_1]],COUNTRY]]',
					TemplateType::AUTOCOMPLETE => '[", ",[ADDRESS_LINE_1,ADDRESS_LINE_2,[" ",[POSTAL_CODE,LOCALITY]]]]',
					TemplateType::ADDRESS_LINE_1 => '[" ",[STREET,BUILDING]]',
				],
				'code' => 'EU',
				'fieldForUnRecognized' => FieldType::ADDRESS_LINE_2,
				'fieldCollection' => [
					[
						'sort' => 600,
						'type' => FieldType::ADDRESS_LINE_2,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADDR_2', $languageId),
						'description' => ''
					],
					[
						'sort' => 500,
						'type' => FieldType::ADDRESS_LINE_1,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADDR_1', $languageId),
						'description' => ''
					],
					[
						'sort' => 400,
						'type' => FieldType::LOCALITY,
						'name' => self::getMessage('LOCATION_REPO_FRMT_LOCALITY', $languageId),
						'description' => ''
					],
					[
						'sort' => 350,
						'type' => FieldType::ADM_LEVEL_2,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADM_LEVEL_2', $languageId),
						'description' =>''
					],
					[
						'sort' => 300,
						'type' => FieldType::ADM_LEVEL_1,
						'name' => self::getMessage('LOCATION_REPO_FRMT_REGION', $languageId),
						'description' =>''
					],
					[
						'sort' => 200,
						'type' => FieldType::COUNTRY,
						'name' => self::getMessage('LOCATION_REPO_FRMT_COUNTRY', $languageId),
						'description' => ''
					],
					[
						'sort' => 100,
						'type' => FieldType::POSTAL_CODE,
						'name' => self::getMessage('LOCATION_REPO_FRMT_POSTAL_CODE', $languageId),
						'description' => ''
					]
				]
			],
			//todo: state
			'US' => [
				'name' => self::getMessage('LOCATION_REPO_FRMT_US_NAME', $languageId),
				'description' => self::getMessage('LOCATION_REPO_FRMT_US_DESCR', $languageId),
				'delimiter' => ' ',
				'sort' => 300,
				'templateCollection' => [
					TemplateType::DEFAULT =>
						'["#S#",[ADDRESS_LINE_1:N,ADDRESS_LINE_2,[" ",[LOCALITY,ADM_LEVEL_2,ADM_LEVEL_1,'
						. 'POSTAL_CODE:U]],COUNTRY:U]]',
					TemplateType::AUTOCOMPLETE => '[", ",[LOCALITY,ADDRESS_LINE_1,ADDRESS_LINE_2]]',
					TemplateType::ADDRESS_LINE_1 => '[", ",[STREET,BUILDING]]',
				],
				'code' => 'US',
				'fieldForUnRecognized' => FieldType::ADDRESS_LINE_2,
				'fieldCollection' => [
					[
						'sort' => 700,
						'type' => FieldType::ADDRESS_LINE_2,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADDR_2', $languageId),
						'description' => ''
					],
					[
						'sort' => 600,
						'type' => FieldType::ADDRESS_LINE_1,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADDR_1', $languageId),
						'description' => ''
					],
					[
						'sort' => 500,
						'type' => FieldType::LOCALITY,
						'name' => self::getMessage('LOCATION_REPO_FRMT_LOCALITY', $languageId),
						'description' => ''
					],
					[
						'sort' => 400,
						'type' => FieldType::ADM_LEVEL_2,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADM_LEVEL_2', $languageId),
						'description' =>''
					],
					[
						'sort' => 300,
						'type' => FieldType::ADM_LEVEL_1,
						'name' => self::getMessage('LOCATION_REPO_FRMT_REGION', $languageId),
						'description' =>''
					],
					[
						'sort' => 200,
						'type' => FieldType::COUNTRY,
						'name' => self::getMessage('LOCATION_REPO_FRMT_COUNTRY', $languageId),
						'description' => ''
					],
					[
						'sort' => 100,
						'type' => FieldType::POSTAL_CODE,
						'name' => self::getMessage('LOCATION_REPO_FRMT_POSTAL_CODE', $languageId),
						'description' => ''
					]
				]
			],
			'UK' => [
				'name' => self::getMessage('LOCATION_REPO_FRMT_UK_NAME', $languageId),
				'description' => self::getMessage('LOCATION_REPO_FRMT_UK_DESCR', $languageId),
				'delimiter' => ' ',
				'sort' => 400,
				'templateCollection' => [
					TemplateType::DEFAULT =>
						'["#S#",[ADDRESS_LINE_1:N,ADDRESS_LINE_2,LOCALITY:U,ADM_LEVEL_2:U,ADM_LEVEL_1:U,'
						. 'POSTAL_CODE:U,COUNTRY]]',
					TemplateType::AUTOCOMPLETE => '[", ",[LOCALITY,ADDRESS_LINE_1,ADDRESS_LINE_2]]',
					TemplateType::ADDRESS_LINE_1 => '[", ",[STREET,BUILDING]]',
				],
				'code' => 'UK',
				'fieldForUnRecognized' => FieldType::ADDRESS_LINE_2,
				'fieldCollection' => [
					[
						'sort' => 400,
						'type' => FieldType::ADDRESS_LINE_2,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADDR_2', $languageId),
						'description' => ''
					],
					[
						'sort' => 400,
						'type' => FieldType::ADDRESS_LINE_1,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADDR_1', $languageId),
						'description' => ''
					],
					[
						'sort' => 300,
						'type' => FieldType::LOCALITY,
						'name' => self::getMessage('LOCATION_REPO_FRMT_LOCALITY', $languageId),
						'description' => ''
					],
					[
						'sort' => 200,
						'type' => FieldType::COUNTRY,
						'name' => self::getMessage('LOCATION_REPO_FRMT_COUNTRY', $languageId),
						'description' => ''
					],
					[
						'sort' => 100,
						'type' => FieldType::POSTAL_CODE,
						'name' => self::getMessage('LOCATION_REPO_FRMT_POSTAL_CODE', $languageId),
						'description' => ''
					]
				]
			],
			'RU_2' => [
				'name' => self::getMessage('LOCATION_REPO_FRMT_RUS_2_NAME', $languageId),
				'description' => self::getMessage('LOCATION_REPO_FRMT_RUS_2_DESCR', $languageId),
				'delimiter' => ', ',
				'sort' => 500,
				'templateCollection' => [
					TemplateType::DEFAULT =>
						'["#S#",[POSTAL_CODE,COUNTRY,ADM_LEVEL_1,ADM_LEVEL_2,LOCALITY,ADDRESS_LINE_1:N,'
						. 'ADDRESS_LINE_2]]',
					TemplateType::AUTOCOMPLETE => '[", ",[LOCALITY,ADDRESS_LINE_1,ADDRESS_LINE_2]]',
					TemplateType::ADDRESS_LINE_1 => '[", ",[STREET,BUILDING]]',
				],
				'code' => 'RU_2',
				'fieldForUnRecognized' => FieldType::ADDRESS_LINE_2,
				'fieldCollection' => [
					[
						'sort' => 600,
						'type' => FieldType::ADDRESS_LINE_2,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADDR_2', $languageId),
						'description' => ''
					],
					[
						'sort' => 500,
						'type' => FieldType::ADDRESS_LINE_1,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADDR_1', $languageId),
						'description' => ''
					],
					[
						'sort' => 400,
						'type' => FieldType::LOCALITY,
						'name' => self::getMessage('LOCATION_REPO_FRMT_LOCALITY', $languageId),
						'description' => ''
					],
					[
						'sort' => 350,
						'type' => FieldType::ADM_LEVEL_2,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADM_LEVEL_2', $languageId),
						'description' =>''
					],
					[
						'sort' => 300,
						'type' => FieldType::ADM_LEVEL_1,
						'name' => self::getMessage('LOCATION_REPO_FRMT_REGION', $languageId),
						'description' =>''
					],
					[
						'sort' => 200,
						'type' => FieldType::COUNTRY,
						'name' => self::getMessage('LOCATION_REPO_FRMT_COUNTRY', $languageId),
						'description' => ''
					],
					[
						'sort' => 100,
						'type' => FieldType::POSTAL_CODE,
						'name' => self::getMessage('LOCATION_REPO_FRMT_POSTAL_CODE', $languageId),
						'description' => ''
					]
				]
			],
			'BR' => [
				'name' => self::getMessage('LOCATION_REPO_FRMT_BR_NAME', $languageId),
				'description' => self::getMessage('LOCATION_REPO_FRMT_BR_DESCR', $languageId),
				'delimiter' => ', ',
				'sort' => 600,
				'templateCollection' => [
					TemplateType::DEFAULT =>
						'["#S#",[[", ",[ADDRESS_LINE_1:N,ADDRESS_LINE_2]],SUB_LOCALITY_LEVEL_1,[" ",[LOCALITY,'
						. '[" - ",[ADM_LEVEL_2,ADM_LEVEL_1]]]],POSTAL_CODE,COUNTRY]]',
					TemplateType::AUTOCOMPLETE => '[", ",[LOCALITY,ADDRESS_LINE_1,ADDRESS_LINE_2]]',
					TemplateType::ADDRESS_LINE_1 => '[", ",[STREET,BUILDING]]',
				],
				'code' => 'BR',
				'fieldForUnRecognized' => FieldType::ADDRESS_LINE_2,
				'fieldCollection' => [
					[
						'sort' => 800,
						'type' => FieldType::ADDRESS_LINE_2,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADDR_2', $languageId),
						'description' => ''
					],
					[
						'sort' => 700,
						'type' => FieldType::ADDRESS_LINE_1,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADDR_1', $languageId),
						'description' => ''
					],
					[
						'sort' => 600,
						'type' => FieldType::LOCALITY,
						'name' => self::getMessage('LOCATION_REPO_FRMT_LOCALITY', $languageId),
						'description' => ''
					],
					[
						'sort' => 500,
						'type' => FieldType::SUB_LOCALITY_LEVEL_1,
						'name' => self::getMessage('LOCATION_REPO_FRMT_SUB_LOCALITY_LEVEL_1_NEIGHBORHOOD', $languageId),
						'description' => ''
					],
					[
						'sort' => 400,
						'type' => FieldType::ADM_LEVEL_2,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADM_LEVEL_2_MUNICIPALITY', $languageId),
						'description' => ''
					],
					[
						'sort' => 300,
						'type' => FieldType::ADM_LEVEL_1,
						'name' => self::getMessage('LOCATION_REPO_FRMT_STATE', $languageId),
						'description' =>''
					],
					[
						'sort' => 200,
						'type' => FieldType::POSTAL_CODE,
						'name' => self::getMessage('LOCATION_REPO_FRMT_POSTAL_CODE', $languageId),
						'description' => ''
					],
					[
						'sort' => 100,
						'type' => FieldType::COUNTRY,
						'name' => self::getMessage('LOCATION_REPO_FRMT_COUNTRY', $languageId),
						'description' => ''
					],
				]
			],
			'DE' => [
				'name' => self::getMessage('LOCATION_REPO_FRMT_DE_NAME', $languageId),
				'description' => self::getMessage('LOCATION_REPO_FRMT_EU_DESCR', $languageId),
				'delimiter' => ' ',
				'sort' => 700,
				'templateCollection' => [
					TemplateType::DEFAULT =>
						'["#S#",[ADDRESS_LINE_1:N,ADDRESS_LINE_2,[" ",[POSTAL_CODE,LOCALITY]],COUNTRY]]',
					TemplateType::AUTOCOMPLETE => '[", ",[ADDRESS_LINE_1,ADDRESS_LINE_2,LOCALITY]]',
					TemplateType::ADDRESS_LINE_1 => '[" ",[STREET,BUILDING]]',
				],
				'code' => 'DE',
				'fieldForUnRecognized' => FieldType::ADDRESS_LINE_2,
				'fieldCollection' => [
					[
						'sort' => 100,
						'type' => FieldType::ADDRESS_LINE_1,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADDR_1', $languageId),
						'description' => ''
					],
					[
						'sort' => 200,
						'type' => FieldType::ADDRESS_LINE_2,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADDR_2', $languageId),
						'description' => ''
					],
					[
						'sort' => 300,
						'type' => FieldType::POSTAL_CODE,
						'name' => self::getMessage('LOCATION_REPO_FRMT_POSTAL_CODE', $languageId),
						'description' => ''
					],
					[
						'sort' => 400,
						'type' => FieldType::LOCALITY,
						'name' => self::getMessage('LOCATION_REPO_FRMT_LOCALITY', $languageId),
						'description' => ''
					],
					[
						'sort' => 500,
						'type' => FieldType::COUNTRY,
						'name' => self::getMessage('LOCATION_REPO_FRMT_COUNTRY', $languageId),
						'description' => ''
					],
				]
			],
			'UZ' => [
				'name' => self::getMessage('LOCATION_REPO_FRMT_UZ_NAME', $languageId),
				'description' => self::getMessage('LOCATION_REPO_FRMT_UZ_DESCR', $languageId),
				'delimiter' => ', ',
				'sort' => 800,
				'templateCollection' => [
					TemplateType::DEFAULT =>
						'["#S#",[POSTAL_CODE,COUNTRY,ADM_LEVEL_1,ADM_LEVEL_2,LOCALITY,ADDRESS_LINE_1:N,'
						. 'ADDRESS_LINE_2]]',
					TemplateType::AUTOCOMPLETE => '[", ",[LOCALITY,ADDRESS_LINE_1,ADDRESS_LINE_2]]',
					TemplateType::ADDRESS_LINE_1 => '[", ",[STREET,BUILDING]]',
				],
				'code' => 'UZ',
				'fieldForUnRecognized' => FieldType::ADDRESS_LINE_2,
				'fieldCollection' => [
					[
						'sort' => 600,
						'type' => FieldType::ADDRESS_LINE_2,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADDR_2', $languageId),
						'description' => ''
					],
					[
						'sort' => 500,
						'type' => FieldType::ADDRESS_LINE_1,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADDR_1', $languageId),
						'description' => ''
					],
					[
						'sort' => 400,
						'type' => FieldType::LOCALITY,
						'name' => self::getMessage('LOCATION_REPO_FRMT_LOCALITY', $languageId),
						'description' => ''
					],
					[
						'sort' => 350,
						'type' => FieldType::ADM_LEVEL_2,
						'name' => self::getMessage('LOCATION_REPO_FRMT_ADM_LEVEL_2', $languageId),
						'description' =>''
					],
					[
						'sort' => 300,
						'type' => FieldType::ADM_LEVEL_1,
						'name' => self::getMessage('LOCATION_REPO_FRMT_REGION', $languageId),
						'description' =>''
					],
					[
						'sort' => 200,
						'type' => FieldType::COUNTRY,
						'name' => self::getMessage('LOCATION_REPO_FRMT_COUNTRY', $languageId),
						'description' => ''
					],
					[
						'sort' => 100,
						'type' => FieldType::POSTAL_CODE,
						'name' => self::getMessage('LOCATION_REPO_FRMT_POSTAL_CODE', $languageId),
						'description' => ''
					]
				]
			],
		];
	}

	/**
	 * @param string $code
	 * @param string $languageId
	 * @return array|null
	 */
	public static function getByCode(string $code, string $languageId): ?array
	{
		$data = self::getAll($languageId);
		return $data[$code] ?? null;
	}

	/**
	 * @param string $code
	 * @param string $languageId Language id checked by getAll(), empty for an invalid one.
	 * @return string|null
	 */
	private static function getMessage(string $code, string $languageId): ?string
	{
		if ($languageId === '')
		{
			return '';
		}

		return Loc::getMessage($code, null, $languageId);
	}
}
