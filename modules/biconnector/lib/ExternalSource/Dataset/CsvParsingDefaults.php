<?php

namespace Bitrix\BIConnector\ExternalSource\Dataset;

use Bitrix\BIConnector\ExternalSource\Const\Delimiter;
use Bitrix\BIConnector\ExternalSource\Const\Encoding;

final class CsvParsingDefaults
{
	public static function getFileProperties(): array
	{
		return [
			'encoding' => Encoding::UTF8->value,
			'separator' => Delimiter::COMMA->value,
			'firstLineHeader' => true,
		];
	}

	public static function getSettings(): array
	{
		$properties = self::getFileProperties();

		return [
			'encoding' => $properties['encoding'],
			'delimiter' => $properties['separator'],
			'hasHeaders' => $properties['firstLineHeader'],
		];
	}
}
