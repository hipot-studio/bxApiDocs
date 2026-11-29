<?php

namespace Bitrix\Sign\Service\HandOut;

use Bitrix\Main;
use Bitrix\Sign\Factory\FieldValue;
use Bitrix\Sign\Helper\Field\NameHelper;
use Bitrix\Sign\Item;
use Bitrix\Sign\Type\FieldType;

final class DocumentFieldSnapshotService
{
	private const STATIC_FIELDS = [
		'SMART_B2E_DOC_TITLE' => FieldType::STRING,
		'SMART_B2E_DOC_XML_ID' => FieldType::STRING,
		'SMART_B2E_DOC_NUMBER' => FieldType::STRING,
		'SMART_B2E_DOC_SOURCE_DESCRIPTION' => FieldType::STRING,
		'SMART_B2E_DOC_LAST_ACTIVITY_BY' => FieldType::STRING,
		'SMART_B2E_DOC_WEBFORM_ID' => FieldType::STRING,
		'SMART_B2E_DOC_BEGINDATE' => FieldType::DATE,
		'SMART_B2E_DOC_CLOSEDATE' => FieldType::DATE,
		'SMART_B2E_DOC_LAST_ACTIVITY_TIME' => FieldType::DATE,
		'SMART_B2E_DOC_STAGE_ID' => FieldType::LIST,
		'SMART_B2E_DOC_SOURCE_ID' => FieldType::LIST,
	];

	private readonly FieldValue $fieldValue;

	public function __construct(?FieldValue $fieldValue = null)
	{
		$this->fieldValue = $fieldValue ?? new FieldValue();
	}

	public static function makeKey(string $code, string $type, string $subfield): string
	{
		$type = self::normalizeFieldType($code, $type, $subfield);

		return Main\Web\Json::encode([$code, $type, $subfield], 0);
	}

	private static function normalizeFieldType(string $code, string $type, string $subfield): string
	{
		return $code === 'SMART_B2E_DOC_WEBFORM_ID' && $type === FieldType::INTEGER && $subfield === ''
			? FieldType::STRING
			: $type;
	}

	/** @param list<string> $fieldNames */
	public function capture(Item\Document $source, array $fieldNames): Main\Result
	{
		$result = new Main\Result();
		$values = [];
		try
		{
			$fieldValue = $this->fieldValue->forDocumentReferenceCapture($source);
			foreach ($fieldNames as $fieldName)
			{
				if (!is_string($fieldName) || !NameHelper::isValidFieldName($fieldName))
				{
					continue;
				}
				$parsed = NameHelper::parse($fieldName);
				$code = $parsed['fieldCode'];
				$subfield = $parsed['subfieldCode'];
				$type = self::normalizeFieldType($code, $parsed['fieldType'], $subfield);
				$isStatic = (self::STATIC_FIELDS[$code] ?? null) === $type && $subfield === '';
				$isUserField = preg_match('/^SMART_B2E_DOC_UF_CRM_SMART_B2E_DOC_[0-9]{13}$/D', $code) === 1
					&& in_array($type, [
						FieldType::STRING, FieldType::DATE, FieldType::DATETIME, FieldType::INTEGER,
						FieldType::DOUBLE, 'boolean', FieldType::ADDRESS, FieldType::LIST, FieldType::ENUMERATION,
					], true)
					&& ($subfield === '' || $type === FieldType::ADDRESS)
				;
				if (!$isStatic && !$isUserField)
				{
					continue;
				}
				$key = self::makeKey($code, $type, $subfield);
				if (array_key_exists($key, $values))
				{
					continue;
				}
				$value = $fieldValue->createDocumentReferenceValue($source, $fieldName);
				$text = $value?->fileId === null ? $value?->text : null;
				$values[$key] = is_string($text) && $text !== '' && mb_check_encoding($text, 'UTF-8')
					? $text
					: null;
			}
		}
		catch (\Throwable)
		{
			return $result->addError(new Main\Error(
				'Unable to capture document fields.',
				'SIGN_HAND_OUT_DOCUMENT_FIELDS_CAPTURE_FAILED',
			));
		}

		return $result->setData(['documentFields' => $values]);
	}
}
