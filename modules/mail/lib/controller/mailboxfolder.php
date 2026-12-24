<?php

namespace Bitrix\Mail\Controller;

use Bitrix\Intranet;
use Bitrix\Mail\Internal\Service\Folder\FolderManagementPolicy;
use Bitrix\Mail\Internal\Service\Folder\FolderService;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

Loc::loadMessages(__FILE__);

/**
 * Folders of a Mail24 mailbox: creates them on the mail server.
 *
 * Every action checks the right to manage the folders of the mailbox itself and answers a refusal with
 * MAIL_FOLDER_ACCESS_DENIED: a refusal of the access attribute of the framework reaches the client without errors.
 */
class MailboxFolder extends Controller
{
	private const ERROR_MESSAGE_KEYS = [
		'MAIL_FOLDER_NAME_EMPTY' => 'MAIL_MAILBOX_FOLDER_ERROR_NAME_EMPTY',
		'MAIL_FOLDER_NAME_TOO_LONG' => 'MAIL_MAILBOX_FOLDER_ERROR_NAME_TOO_LONG',
		'MAIL_FOLDER_NAME_DELIMITER' => 'MAIL_MAILBOX_FOLDER_ERROR_NAME_DELIMITER',
		'MAIL_FOLDER_DUPLICATE' => 'MAIL_MAILBOX_FOLDER_ERROR_DUPLICATE',
		'MAIL_FOLDER_DEPTH_LIMIT' => 'MAIL_MAILBOX_FOLDER_ERROR_DEPTH_LIMIT',
		'MAIL_FOLDER_PARENT_INVALID' => 'MAIL_MAILBOX_FOLDER_ERROR_PARENT_INVALID',
		'MAIL_FOLDER_SYSTEM' => 'MAIL_MAILBOX_FOLDER_ERROR_SYSTEM',
		'MAIL_FOLDER_SERVER_REFUSED' => 'MAIL_MAILBOX_FOLDER_ERROR_SERVER_REFUSED',
		'MAIL_FOLDER_SERVER_UNAVAILABLE' => 'MAIL_MAILBOX_FOLDER_ERROR_SERVER_UNAVAILABLE',
		'MAIL_FOLDER_ACCESS_DENIED' => 'MAIL_MAILBOX_FOLDER_ERROR_ACCESS_DENIED',
		'MAIL_FOLDER_NOT_MAIL24' => 'MAIL_MAILBOX_FOLDER_ERROR_NOT_MAIL24',
		'MAIL_FOLDER_FEATURE_DISABLED' => 'MAIL_MAILBOX_FOLDER_ERROR_FEATURE_DISABLED',
		'MAIL_FOLDER_MAILBOX_BLOCKED' => 'MAIL_MAILBOX_FOLDER_ERROR_MAILBOX_BLOCKED',
		'MAIL_FOLDER_OPERATION_IN_PROGRESS' => 'MAIL_MAILBOX_FOLDER_ERROR_OPERATION_IN_PROGRESS',
	];

	private ?FolderManagementPolicy $policy = null;
	private ?FolderService $folderService = null;

	protected function getDefaultPreFilters(): array
	{
		$filters = [
			new ActionFilter\Authentication(),
			new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
			new ActionFilter\Csrf(),
		];
		if (Loader::includeModule('intranet'))
		{
			$filters[] = new Intranet\ActionFilter\IntranetUser();
		}

		return $filters;
	}

	/**
	 * @param int $parentId 0 for a folder at the top of the personal folders
	 * @return array{folder: array, tree: array}|null
	 */
	public function createAction(int $mailboxId, string $name, int $parentId = 0): ?array
	{
		if (!$this->checkAccess($mailboxId))
		{
			return null;
		}

		return $this->respond($this->getFolderService()->create($mailboxId, $name, $parentId));
	}

	protected function getPolicy(): FolderManagementPolicy
	{
		return $this->policy ??= new FolderManagementPolicy();
	}

	protected function getFolderService(): FolderService
	{
		return $this->folderService ??= new FolderService();
	}

	protected function getCurrentUserId(): int
	{
		return (int)($this->getCurrentUser()?->getId() ?? 0);
	}

	private function checkAccess(int $mailboxId): bool
	{
		$checked = $this->getPolicy()->check($mailboxId, $this->getCurrentUserId());
		if ($checked->isSuccess())
		{
			return true;
		}

		$this->respond($checked);

		return false;
	}

	private function respond(Result $result): ?array
	{
		if ($result->isSuccess())
		{
			return $result->getData();
		}

		foreach ($result->getErrors() as $error)
		{
			$this->addError($this->localizeError($error));
		}

		return null;
	}

	private function localizeError(Error $error): Error
	{
		$code = (string)$error->getCode();
		$key = self::ERROR_MESSAGE_KEYS[$code] ?? null;
		$message = $key === null ? null : Loc::getMessage($key);

		return new Error((string)($message ?? $error->getMessage()), $code, $error->getCustomData());
	}
}
