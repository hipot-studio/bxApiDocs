<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Agent\AddressBook;

use Bitrix\Mail\Internals\MailContactTable;
use Bitrix\Mail\Public\Service\AddressBook\ContactTouchService;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Diag\EventLogger;
use Bitrix\Main\Update\Stepper;

/**
 * One-off conversion of the addresses the old code stored as written to the lower case the address book is searched
 * in, the way main converted the sender addresses (SenderEmailNormalization). Only a case-sensitive engine needs it:
 * the updater binds it there together with the mark the folded lookups of the address book wait for.
 */
final class ContactEmailLowerCaseStepper extends Stepper
{
	/** While the mark stands, an address not found exactly is also looked up with the case folded. */
	public const PENDING_OPTION = 'contact_email_lower_case_pending';

	/** Audit type of the event log record left by a row the walk could not write. */
	public const FAILED_ROW_AUDIT_TYPE = 'MAIL_CONTACT_EMAIL_LOWER_CASE_FAILED';

	private const LIMIT = 100;

	protected static $moduleId = 'mail';

	public function execute(array &$option)
	{
		if (!isset($option['lastId']))
		{
			$option['count'] = $this->countContacts();
			$option['steps'] = 0;
			$option['lastId'] = 0;
		}

		$rows = $this->readPortion((int)$option['lastId']);
		if ($rows === [])
		{
			Option::delete(self::$moduleId, ['name' => self::PENDING_OPTION]);

			return self::FINISH_EXECUTION;
		}

		foreach ($rows as $row)
		{
			$this->convertRow((int)$row['ID'], (int)$row['USER_ID'], (string)$row['EMAIL']);
			$option['lastId'] = (int)$row['ID'];
		}

		$option['steps'] = (int)($option['steps'] ?? 0) + count($rows);

		return self::CONTINUE_EXECUTION;
	}

	private function convertRow(int $contactId, int $userId, string $email): void
	{
		// the comparison belongs in PHP: a case-insensitive collation sees no difference
		$normalized = ContactTouchService::normalizeEmail($email);
		if ($normalized === $email || $this->hasLowerCasedTwin($contactId, $userId, $normalized))
		{
			// the twin stored in the lower case is the one the exact lookup finds
			return;
		}

		try
		{
			$result = MailContactTable::update($contactId, ['EMAIL' => $normalized]);
			$errors = $result->isSuccess() ? [] : $result->getErrorMessages();
		}
		catch (\Bitrix\Main\DB\SqlQueryException $exception)
		{
			// a twin written between the check and the update holds the unique key
			$errors = [$exception->getMessage()];
		}

		if ($errors !== [])
		{
			// the cursor has moved past the row, so the fact is kept in the log and the walk goes on
			(new EventLogger(self::$moduleId, self::FAILED_ROW_AUDIT_TYPE))->warning(
				'Contact #{contactId} kept its address as written: {errors}',
				['contactId' => $contactId, 'errors' => implode('; ', $errors)],
			);
		}
	}

	private function hasLowerCasedTwin(int $contactId, int $userId, string $normalized): bool
	{
		$row = MailContactTable::query()
			->setSelect(['ID'])
			->where('USER_ID', $userId)
			->where('EMAIL', $normalized)
			->whereNot('ID', $contactId)
			->setLimit(1)
			->fetch()
		;

		return is_array($row);
	}

	private function countContacts(): int
	{
		$connection = Application::getConnection();

		return (int)$connection->queryScalar(
			'SELECT COUNT(*) FROM ' . $connection->getSqlHelper()->quote(MailContactTable::getTableName())
		);
	}

	/**
	 * A cursor over the primary key without OFFSET: the walk does not read again the rows it has passed.
	 */
	private function readPortion(int $lastId): array
	{
		$connection = Application::getConnection();
		$table = $connection->getSqlHelper()->quote(MailContactTable::getTableName());

		return $connection->query(
			"SELECT ID, USER_ID, EMAIL FROM {$table} WHERE ID > {$lastId} ORDER BY ID ASC LIMIT " . self::LIMIT
		)->fetchAll();
	}
}
