<?php

namespace Bitrix\Mail\Controller;

use Bitrix\Mail\Internal\Repository\AddressBook\ContactTouchRepository;
use Bitrix\Mail\Internal\Service\AddressBook\CsvExportService;
use Bitrix\Mail\Message;
use Bitrix\Mail\Public\Service\AddressBook\ContactTouchService;
use Bitrix\Mail\Public\Service\AddressBook\TouchMode;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\Engine\Response\File;
use Bitrix\Main\Loader;
use Bitrix\Mail\Internals\MailContactTable;
use Bitrix\Main\Localization\Loc;
use Bitrix\UI\EntitySelector\ItemCollection;

/**
 * Class AddressBook
 * @package Bitrix\Mail\Controller
 */
class AddressBook extends Controller
{
	private function isUserAdmin()
	{
		global $USER;
		if (!(is_object($USER) && $USER->IsAuthorized()))
		{
			return false;
		}

		return $USER->isAdmin() || $USER->canDoOperation('bitrix24_config');
	}

	/**
	 * @param $idSet
	 *
	 * @return bool
	 * @throws \Exception
	 */
	public function removeContactsAction($idSet)
	{
		$currentUserId = $this->getCurrentUser()?->getId();

		if (!Loader::includeModule('mail') || is_null($currentUserId))
		{
			return false;
		}

		foreach ($idSet as $id)
		{
			$contactToDelete = MailContactTable::getRow(
				[
					'filter' => [
						'=ID' => $id,
						'=USER_ID' => $currentUserId,
					],
				]
			);

			if (is_null($contactToDelete))
			{
				return false;
			}

			MailContactTable::delete($id);
		}

		return true;
	}

	/**
	 * @param string $email
	 * @return int
	 */
	public function getContactIdByEmailAction(string $email): int
	{
		$currentUserId = $this->getCurrentUser()?->getId();

		if (is_null($currentUserId) || !Loader::includeModule('mail'))
		{
			return 0;
		}

		$id = (int)(MailContactTable::getContactByEmail($email, $currentUserId)['ID'] ?? 0);
		if ($id > 0 || !ContactTouchRepository::isFoldedLookupNeeded())
		{
			return $id;
		}

		// An old collected row keeps the address as it was written; the save answers it in the lower case.
		$row = MailContactTable::query()
			->setSelect(['ID'])
			->where('USER_ID', (int)$currentUserId)
			->whereExpr(ContactTouchRepository::foldedEmailCondition([trim($email)]), ['EMAIL'])
			->setOrder(['ID' => 'ASC'])
			->setLimit(1)
			->fetch()
		;

		return is_array($row) ? (int)$row['ID'] : 0;
	}

	/**
	 * Adds a contact to the personal address book of the current user or saves an edited one; both are a touch
	 * that makes the contact visible. A hidden contact with the same address is touched under its own ID.
	 *
	 * Errors: INVALID_EMAIL; CONTACT_EMAIL_ALREADY_EXISTS with customData `lastFound` [{ID, NAME, EMAIL}] when an
	 * edited contact takes the address of another one; CONTACT_NOT_FOUND for a contact of somebody else.
	 *
	 * @param $contactData array{ID: int|string, NAME: string, EMAIL: string, COLOR?: string, INITIALS?: string}
	 *
	 * @return ItemCollection
	 */
	public function saveContactAction($contactData): ItemCollection
	{
		$selectedRecipientsForDialog = Message::getSelectedRecipientsForDialog();

		if (!Loader::includeModule('mail') || !is_array($contactData))
		{
			return $selectedRecipientsForDialog;
		}

		$currentUserId = (int)$this->getCurrentUser()?->getId();
		if ($currentUserId <= 0)
		{
			return $selectedRecipientsForDialog;
		}

		$email = ContactTouchService::normalizeEmail((string)($contactData['EMAIL'] ?? ''));
		if (!ContactTouchService::isValidEmail($email))
		{
			$this->addError(new Error(
				Loc::getMessage('MAIL_ADDRESSBOOK_ERROR_INVALID_EMAIL'),
				ContactTouchService::ERROR_INVALID_EMAIL,
			));

			return $selectedRecipientsForDialog;
		}

		$contact = [
			'EMAIL' => $email,
			'NAME' => (string)($contactData['NAME'] ?? ''),
			'ICON' => [
				'INITIALS' => $contactData['INITIALS'] ?? '',
				'COLOR' => $contactData['COLOR'] ?? '',
			],
		];

		$service = new ContactTouchService();
		$id = $contactData['ID'] ?? 'new';
		$result = $id === 'new'
			? $service->touch($currentUserId, [$contact], TouchMode::Manual)
			: $service->edit($currentUserId, (int)$id, $contact)
		;

		if (!$result->isSuccess())
		{
			$this->addErrors(array_map($this->localizeError(...), $result->getErrors()));

			return $selectedRecipientsForDialog;
		}

		return Message::getSelectedRecipientsForDialog([
			[
				'email' => $email,
				'name' => (string)($result->getData()['names'][$email] ?? trim($contact['NAME'])),
			],
		]);
	}

	/**
	 * Downloads the visible part of the personal address book of the current user as a CSV file.
	 * Called by GET with `sessid`: the default prefilters check the authorization and the CSRF token.
	 */
	public function exportCsvAction(): ?File
	{
		$currentUserId = (int)$this->getCurrentUser()?->getId();
		if ($currentUserId <= 0 || !Loader::includeModule('mail'))
		{
			return null;
		}

		// The book has no limit of rows: the file is sent from the disk instead of the memory of the request.
		$path = \CTempFile::GetFileName('address-book.csv');
		CheckDirPath($path);
		$stream = fopen($path, 'w+b');
		if ($stream === false)
		{
			return null;
		}

		try
		{
			(new CsvExportService())->write($currentUserId, $stream);
		}
		finally
		{
			fclose($stream);
		}

		return new File($path, 'address-book.csv', 'text/csv; charset=UTF-8');
	}

	private function localizeError(Error $error): Error
	{
		$message = match ($error->getCode())
		{
			ContactTouchService::ERROR_INVALID_EMAIL => Loc::getMessage('MAIL_ADDRESSBOOK_ERROR_INVALID_EMAIL'),
			ContactTouchService::ERROR_EMAIL_EXISTS => Loc::getMessage('MAIL_ADDRESSBOOK_ERROR_EMAIL_EXISTS'),
			ContactTouchService::ERROR_CONTACT_NOT_FOUND => Loc::getMessage('MAIL_ADDRESSBOOK_ERROR_CONTACT_NOT_FOUND'),
			default => null,
		};

		return $message ? new Error($message, $error->getCode(), $error->getCustomData()) : $error;
	}
}
