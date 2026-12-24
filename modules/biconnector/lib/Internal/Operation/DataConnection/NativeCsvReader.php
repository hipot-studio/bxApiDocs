<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Internal\Operation\DataConnection;

use Bitrix\BIConnector\ExternalSource\Const\Delimiter;
use Bitrix\BIConnector\ExternalSource\Dataset\CsvFilePreview;
use Bitrix\BIConnector\ExternalSource\Dataset\CsvParsingDefaults;
use Bitrix\BIConnector\ExternalSource\Dataset\DatasetFieldsPreparation;
use Bitrix\BIConnector\ExternalSource\Dataset\CsvPreparedFileCheck;
use Bitrix\BIConnector\ExternalSource\Const\DoubleDelimiter;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class NativeCsvReader
{
	public static function inspect(#[\SensitiveParameter] string $path, ?array $settings): Result
	{
		$read = self::read($path, $settings);

		return $read->isSuccess() ? (new Result())->setData(array_diff_key($read->getData(), ['view' => true])) : $read;
	}

	/**
	 * The inspected file together with the preview the interface builds for it, read once.
	 */
	public static function read(#[\SensitiveParameter] string $path, ?array $settings): Result
	{
		$settings ??= CsvParsingDefaults::getSettings();
		if (Delimiter::tryFrom($settings['delimiter']) === null || !is_bool($settings['hasHeaders'])
			|| !in_array(strtoupper($settings['encoding']), array_map('strtoupper', mb_list_encodings()), true))
		{
			return self::invalid();
		}
		$prepared = (new DatasetFieldsPreparation())->prepare([
			'dataFormats' => DatasetFieldsPreparation::getDefaultDataFormats(),
		]);
		$preview = (new CsvFilePreview())->preview(
			['path' => $path] + $settings, [], [], $prepared->getData()['settings'],
		);
		if (!$preview->isSuccess())
		{
			return self::invalid();
		}
		$fields = [];
		foreach ($preview->getData()['view']['headers'] as $header)
		{
			$fields[] = ['externalCode' => (string)$header['externalCode'], 'type' => $header['type']->value]
				+ ($header['description'] !== '' ? ['description' => $header['description']] : []);
		}

		return (new Result())->setData([
			'csv' => $settings, 'rowCount' => $preview->getData()['rowCount'],
			'tables' => [['externalTableId' => 'csv', 'title' => '', 'fields' => $fields]],
			'view' => $preview->getData()['view'],
		]);
	}

	public static function validate(#[\SensitiveParameter] string $path, array $settings, array $table): Result
	{
		$prepared = (new DatasetFieldsPreparation())->prepare([
			'fieldsSettings' => $table['fields'],
			'dataFormats' => array_column($table['formats'], 'format', 'type')
				+ DatasetFieldsPreparation::getDefaultDataFormats(),
		]);
		if (!$prepared->isSuccess())
		{
			return self::invalid();
		}
		$formats = array_column($prepared->getData()['settings'], 'FORMAT', 'TYPE');
		if (DoubleDelimiter::tryFrom($formats['double']) === null)
		{
			return self::invalid();
		}
		$result = (new CsvPreparedFileCheck())->check(
			['path' => $path] + $settings, $prepared->getData()['fields'], $formats,
		);
		if (!$result->isSuccess() || $result->getData()['checkFileErrors'] !== [])
		{
			return self::invalid();
		}

		return new Result();
	}

	private static function invalid(): Result
	{
		return (new Result())
			->addError(new Error('CSV preflight failed.', DataConnectionError::ERROR_INVALID_ARGUMENT))
		;
	}
}
