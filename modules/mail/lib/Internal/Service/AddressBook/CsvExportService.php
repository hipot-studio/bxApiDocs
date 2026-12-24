<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\AddressBook;

use Bitrix\Mail\Internals\MailContactTable;
use Bitrix\Mail\Public\Service\AddressBook\ContactVisibility;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Localization\Loc;
use RuntimeException;

Loc::loadMessages(__FILE__);

/**
 * Writes the visible part of the personal address book of a user as CSV: UTF-8 with a byte order mark,
 * comma-separated, a header row and a row per contact. Cells are protected from formula injection.
 */
final class CsvExportService
{
	private const PAGE_SIZE = 500;
	private const UTF8_BOM = "\xEF\xBB\xBF";
	private const DELIMITER = ',';
	private const ENCLOSURE = '"';
	private const EOL = "\r\n";

	/**
	 * @param resource $stream
	 */
	public function write(int $userId, $stream): void
	{
		if (!is_resource($stream))
		{
			throw new ArgumentException('A writable stream is expected.', 'stream');
		}

		$this->writeRaw($stream, self::UTF8_BOM);
		$this->writeRow($stream, [
			(string)Loc::getMessage('MAIL_ADDRESSBOOK_CSV_COLUMN_NAME'),
			(string)Loc::getMessage('MAIL_ADDRESSBOOK_CSV_COLUMN_EMAIL'),
		]);

		if ($userId <= 0)
		{
			return;
		}

		$lastId = 0;
		do
		{
			$rows = MailContactTable::getList([
				'select' => ['ID', 'NAME', 'EMAIL'],
				'filter' => [
					'=USER_ID' => $userId,
					'>ID' => $lastId,
					...ContactVisibility::listFilter(),
				],
				'order' => ['ID' => 'ASC'],
				'limit' => self::PAGE_SIZE,
			])->fetchAll();

			foreach ($rows as $row)
			{
				$this->writeRow($stream, [(string)$row['NAME'], (string)$row['EMAIL']]);
				$lastId = (int)$row['ID'];
			}
		}
		while (count($rows) === self::PAGE_SIZE);
	}

	/**
	 * @param resource $stream
	 * @param list<string> $cells
	 */
	private function writeRow($stream, array $cells): void
	{
		$cells = array_map(CsvCellSanitizer::sanitize(...), $cells);
		if (fputcsv($stream, $cells, self::DELIMITER, self::ENCLOSURE, '', self::EOL) === false)
		{
			throw new RuntimeException('The CSV row could not be written.');
		}
	}

	/**
	 * @param resource $stream
	 */
	private function writeRaw($stream, string $data): void
	{
		if (fwrite($stream, $data) === false)
		{
			throw new RuntimeException('The CSV data could not be written.');
		}
	}
}
