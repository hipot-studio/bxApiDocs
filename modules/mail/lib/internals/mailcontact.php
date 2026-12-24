<?php

namespace Bitrix\Mail\Internals;

use Bitrix\Mail\Internal\Repository\AddressBook\ContactMailboxLinkRepository;
use Bitrix\Mail\Internal\Repository\AddressBook\ContactTouchRepository;
use Bitrix\Main\Application;
use Bitrix\Main\Entity;
use Bitrix\Main\Localization;
use Bitrix\Main;

Localization\Loc::loadMessages(__FILE__);

/**
 * Class MailContactTable
 * @package Bitrix\Mail
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_MailContact_Query query()
 * @method static EO_MailContact_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_MailContact_Result getById($id)
 * @method static EO_MailContact_Result getList(array $parameters = [])
 * @method static EO_MailContact_Entity getEntity()
 * @method static \Bitrix\Mail\Internals\EO_MailContact createObject($setDefaultValues = true)
 * @method static \Bitrix\Mail\Internals\EO_MailContact_Collection createCollection()
 * @method static \Bitrix\Mail\Internals\EO_MailContact wakeUpObject($row)
 * @method static \Bitrix\Mail\Internals\EO_MailContact_Collection wakeUpCollection($rows)
 */
class MailContactTable extends Entity\DataManager
{
	const ADDED_TYPE_FROM = 'FROM';
	const ADDED_TYPE_CC   = 'CC';
	const ADDED_TYPE_BCC  = 'BCC';
	const ADDED_TYPE_TO   = 'TO';
	const ADDED_TYPE_REPLY_TO   = 'REPLY_TO';
	const ADDED_TYPE_MANUAL = 'MANUAL';

	/** Visible in the address book and in the recipient suggestions. */
	const STATUS_ACTIVE = 'ACTIVE';
	/** Collected from incoming mail and hidden until the user touches the address. */
	const STATUS_COLLECTED = 'COLLECTED';
	/**
	 * Visible while the history recalculation checks the contact: the mark is set on the visible contacts of an
	 * owner, a sent letter turns it back into ACTIVE, a touch into TOUCHED, and what is left at the end becomes
	 * COLLECTED.
	 */
	const STATUS_RECOUNTING = 'RECOUNTING';
	/**
	 * Visible; touched while the history recalculation is not finished. The mark of the recalculation spares it,
	 * since the letter of the touch may lie outside the history it reads, and its end turns it into ACTIVE.
	 */
	const STATUS_TOUCHED = 'TOUCHED';

	public static function getFilePath()
	{
		return __FILE__;
	}

	public static function getTableName()
	{
		return 'b_mail_contact';
	}

	public static function getMap()
	{
		return [
			'ID' => [
				'data_type' => 'integer',
				'primary' => true,
				'autocomplete' => true,
			],
			'EMAIL' => [
				'data_type' => 'string',
				// the book keeps an address in the form it is searched in, so every write path of the entity
				// stores it so: add, addMulti, update and updateMulti alike
				'save_data_modification' => static fn(): array => [
					static fn($value) => is_string($value) ? self::normalizeEmail($value) : $value,
				],
			],
			'NAME' => [
				'data_type' => 'string',
			],
			'ICON' => [
				'data_type' => 'string',
				'serialized' => true,
			],
			'FILE_ID' => [
				'data_type' => 'integer',
			],
			'USER_ID' => [
				'data_type' => 'integer',
				'required' => true,
			],
			'ADDED_FROM' => [
				'data_type' => 'string',
			],
			'STATUS' => [
				'data_type' => 'string',
				'default_value' => self::STATUS_ACTIVE,
			],
		];
	}

	/**
	 * A deleted contact keeps no links with the mailboxes.
	 */
	public static function onAfterDelete(Entity\Event $event): void
	{
		$primary = $event->getParameter('primary');
		$contactId = (int)(is_array($primary) ? ($primary['ID'] ?? 0) : $primary);
		(new ContactMailboxLinkRepository())->deleteByContact($contactId);
	}

	/**
	 * Inserts the contacts the user does not have yet; existing rows, their status and name included, stay intact.
	 * A row is stored with its own STATUS, COLLECTED when it carries none.
	 *
	 * @param $contactsData
	 * @throws \Bitrix\Main\Db\SqlQueryException
	 */
	public static function addContactsBatch($contactsData): Main\Result
	{
		$result = new Main\Result();

		if (empty($contactsData))
		{
			return $result;
		}

		static $checkedUserEmails = [];

		$contactsToCheck = [];

		foreach ($contactsData as $item)
		{
			$item['EMAIL'] = self::normalizeEmail((string)$item['EMAIL']);
			$contactsToCheck[$item['USER_ID']][] = $item;
		}

		$alreadyAdded = [];
		$contactsToAdd = [];

		foreach ($contactsToCheck as $userId => $items)
		{
			if (!isset($checkedUserEmails[$userId]))
			{
				$checkedUserEmails[$userId] = [];
			}

			$emailsToCheck = array_diff(array_column($items, 'EMAIL'), $checkedUserEmails[$userId]);

			if (!empty($emailsToCheck))
			{
				$alreadyAdded = static::query()
					->addSelect('EMAIL', 'EMAIL')
					->addSelect('ID', 'ID')
					->addSelect('NAME', 'NAME')
					->where('USER_ID', $userId)
					->whereIn('EMAIL', $emailsToCheck)
					->exec()
					->fetchAll();
				$alreadyAdded = self::withFoldedMatches((int)$userId, $emailsToCheck, $alreadyAdded);
			}

			$alreadyAddedEmail = array_merge(
				array_map(
					static fn($email): string => self::normalizeEmail((string)$email),
					array_column($alreadyAdded, 'EMAIL'),
				),
				$checkedUserEmails[$userId],
			);
			$checkedUserEmails[$userId] = array_merge($checkedUserEmails[$userId], $emailsToCheck);

			foreach ($items as $item)
			{
				if (!in_array($item['EMAIL'], $alreadyAddedEmail, true))
				{
					$contactsToAdd[$item['EMAIL']] = $item;
				}
			}
		}

		if (empty($contactsToAdd))
		{
			$result->addError(new Main\Error(
				'All contacts have already been added to the database',
				'ALL_CONTACTS_ALREADY_ADDED',
				[
					'lastFound' => $alreadyAdded,
				]
			));

			return $result;
		}

		$sqlHelper = Application::getConnection()->getSqlHelper();
		$values = [];

		foreach ($contactsToAdd as $item)
		{
			$item = [
				'USER_ID' => intval($item['USER_ID']),
				'NAME' => "'" . $sqlHelper->forSql(trim($item['NAME'])) . "'",
				'ICON' => $item['ICON'] !== null ? "'" . $sqlHelper->forSql(serialize($item['ICON'])) . "'" : "''",
				'EMAIL' => "'" . $sqlHelper->forSql($item['EMAIL']) . "'",
				'ADDED_FROM' => "'" . $sqlHelper->forSql($item['ADDED_FROM']) . "'",
				'STATUS' => "'" . $sqlHelper->forSql(self::resolveBatchStatus($item['STATUS'] ?? null)) . "'",
			];
			$values[] = implode(", ", $item);
		}

		$values = implode('), (', $values);

		$tableName = static::getTableName();

		Application::getConnection()->query(
			$sqlHelper->getInsertIgnore(
				$tableName,
				"(USER_ID, NAME, ICON, EMAIL, ADDED_FROM, STATUS)",
				" VALUES($values)",
			)
		);

		return $result;
	}

	/**
	 * The form an address is stored and searched in.
	 */
	public static function normalizeEmail(string $email): string
	{
		return mb_strtolower(trim($email));
	}

	/**
	 * Until the old rows of a case-sensitive engine are converted to the lower case, an address not found exactly
	 * may be stored in another case; such a row counts as added, so no second row of the address appears.
	 *
	 * @param string[] $emails Lower-cased addresses looked up.
	 * @param list<array{EMAIL: string, ID: int|string, NAME: string}> $found Rows found exactly.
	 * @return list<array{EMAIL: string, ID: int|string, NAME: string}> The rows found, a folded one under the address
	 *         looked up.
	 */
	private static function withFoldedMatches(int $userId, array $emails, array $found): array
	{
		if (!ContactTouchRepository::isFoldedLookupNeeded())
		{
			return $found;
		}

		$missing = array_values(array_diff(
			$emails,
			array_map(static fn($email): string => self::normalizeEmail((string)$email), array_column($found, 'EMAIL')),
		));
		if ($missing === [])
		{
			return $found;
		}

		$wanted = [];
		foreach ($missing as $email)
		{
			$wanted[ContactTouchRepository::foldEmail($email)] ??= $email;
		}
		$rows = static::query()
			->setSelect(['ID', 'NAME', 'EMAIL'])
			->where('USER_ID', $userId)
			->whereExpr(ContactTouchRepository::foldedEmailCondition($missing), ['EMAIL'])
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;
		foreach ($rows as $row)
		{
			$email = $wanted[ContactTouchRepository::foldEmail((string)$row['EMAIL'])] ?? null;
			if ($email !== null)
			{
				unset($wanted[ContactTouchRepository::foldEmail((string)$row['EMAIL'])]);
				$found[] = ['EMAIL' => $email, 'ID' => $row['ID'], 'NAME' => $row['NAME']];
			}
		}

		return $found;
	}

	private static function resolveBatchStatus(mixed $status): string
	{
		return $status === self::STATUS_ACTIVE ? self::STATUS_ACTIVE : self::STATUS_COLLECTED;
	}

	/**
	 * @param string $email
	 * @param int $userId
	 * @return array
	 */
	public static function getContactByEmail(string $email, int $userId): array
	{
		$contact = [
			'NAME' => '',
			'ID' => 0,
		];

		$email = trim(mb_strtolower($email));

		if (!check_email($email))
		{
			return $contact;
		}

		$contactResult = self::getList(
			[
				'select' => [
					'ID',
					'NAME',
				],
				'filter' => [
					'=USER_ID' => $userId,
					'=EMAIL' => $email,
				],
			]
		)->fetch();

		if (isset($contactResult['ID']))
		{
			$contact = [
				'NAME' => $contactResult['NAME'],
				'ID' => (int) $contactResult['ID'],
			];
		}

		return $contact;
	}
}
