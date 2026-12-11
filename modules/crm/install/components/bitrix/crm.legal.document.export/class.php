<?php

use Bitrix\Crm\V2\Public\Provider\LegalRegistry\ExportProvider;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

/** Serializes a finite ordinal batch for Main Export; it never resolves a request path. */
final class CrmLegalDocumentExportComponent extends CBitrixComponent
{
	public function executeComponent(): array
	{
		try
		{
			if (!Loader::includeModule('crm') || ($this->arParams['STEXPORT_MODE'] ?? null) !== 'Y'
				|| !is_array($this->arParams['REGISTRY_JOB'] ?? null))
			{
				return ['ERROR' => 'NOT_FOUND_OR_DENIED'];
			}
			$userId = (int)CurrentUser::get()->getId();
			$job = $this->arParams['REGISTRY_JOB'];
			$provider = new ExportProvider();
			$state = $provider->getAdapterState($userId, $job);
			if (!$state->isSuccess())
			{
				return ['ERROR' => (string)$state->getErrors()[0]->getCode()];
			}
			$description = $state->getData();
			$cursor = (int)($this->arParams['STEXPORT_LAST_EXPORTED_ID'] ?? -1);
			$limit = (int)($this->arParams['STEXPORT_PAGE_SIZE'] ?? 0);
			if ($limit < 1 || $limit > 100 || $cursor !== $description['cursor']
				|| (int)($this->arParams['STEXPORT_TOTAL_ITEMS'] ?? -1) !== $description['count']
				|| (int)($this->arParams['PAGE_NUMBER'] ?? 0) !== (int)floor($cursor / $limit) + 1
				|| ($this->arParams['EXPORT_TYPE'] ?? null) !== $description['format'])
			{
				return ['ERROR' => 'INVALID_PAYLOAD'];
			}
			$result = $provider->readValues($userId, $job, $cursor, $limit);
			if (!$result->isSuccess())
			{
				return ['ERROR' => (string)$result->getErrors()[0]->getCode()];
			}
			$batch = $result->getData();
			if ($batch['rows'] === [] || count($batch['rows']) !== count($batch['records']))
			{
				return ['ERROR' => 'NOT_FOUND_OR_DENIED'];
			}
			$language = $this->arParams['REGISTRY_LANGUAGE'] ?? '';
			if (!is_string($language) || preg_match('/^[a-z]{2}$/D', $language) !== 1)
			{
				return ['ERROR' => 'INVALID_PAYLOAD'];
			}
			Loc::loadMessages(__FILE__);
			$headers = [];
			foreach ($batch['fields'] as $field)
			{
				$headers[] = Loc::getMessage('CRM_LEGAL_REGISTRY_EXPORT_FIELD_' . strtoupper($field), null, $language);
			}
			$rows = [];
			foreach ($batch['rows'] as $row)
			{
				$cells = [];
				foreach ($row as $field => $value)
				{
					if ($field === 'status')
					{
						$value = Loc::getMessage('CRM_LEGAL_REGISTRY_EXPORT_STATUS_' . strtoupper($value), null, $language);
					}
					$cells[] = is_array($value)
						? json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
						: (string)$value;
				}
				$rows[] = $cells;
			}
			$last = $batch['records'][array_key_last($batch['records'])]['ordinal'];
			$bytes = $description['format'] === 'csv'
				? $this->csv($headers, $rows, $cursor === 0)
				: $this->excel($headers, $rows, $cursor === 0, $last === $description['count']);
			$gate = $provider->readBatch($userId, $job, $cursor, count($batch['records']));
			if (!$gate->isSuccess())
			{
				return ['ERROR' => (string)$gate->getErrors()[0]->getCode()];
			}
			echo $bytes;

			return [
				'PROCESSED_ITEMS' => count($rows),
				'TOTAL_ITEMS' => $description['count'],
				'LAST_EXPORTED_ID' => $last,
			];
		}
		catch (Throwable)
		{
			return ['ERROR' => 'STORAGE_ERROR'];
		}
	}

	private function csv(array $headers, array $rows, bool $first): string
	{
		$bytes = '';
		if ($first)
		{
			array_unshift($rows, $headers);
		}
		foreach ($rows as $row)
		{
			$bytes .= implode(';', array_map(
				static fn(?string $value): string => self::encodeCsvCell($value),
				$row,
			)) . "\n";
		}

		return $bytes;
	}

	private static function encodeCsvCell(?string $value): string
	{
		return '"' . str_replace('"', '""', self::encodeSpreadsheetLiteral($value)) . '"';
	}

	private static function encodeSpreadsheetLiteral(?string $value): string
	{
		$value ??= '';
		// Invalid UTF-8 also gets a text prefix.
		if (preg_match('/\A[\p{Z}\p{C}]*[=+\-@]/u', $value) !== 0)
		{
			$value = "'" . $value;
		}

		return $value;
	}

	private function excel(array $headers, array $rows, bool $first, bool $last): string
	{
		$bytes = '';
		if ($first)
		{
			$bytes = '<html><head><meta charset="UTF-8"></head><body><table border="1"><thead><tr>';
			foreach ($headers as $header)
			{
				$bytes .= '<th>' . htmlspecialcharsbx(self::encodeSpreadsheetLiteral($header)) . '</th>';
			}
			$bytes .= '</tr></thead><tbody>';
		}
		foreach ($rows as $row)
		{
			$bytes .= '<tr>';
			foreach ($row as $value)
			{
				$bytes .= '<td style="mso-number-format:\'\\@\'">'
					. htmlspecialcharsbx(self::encodeSpreadsheetLiteral($value)) . '</td>';
			}
			$bytes .= '</tr>';
		}
		if ($last)
		{
			$bytes .= '</tbody></table></body></html>';
		}

		return $bytes;
	}
}
