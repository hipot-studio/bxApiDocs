<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Folder;

use Bitrix\Main\Error;

/**
 * Codes of the folder errors. The value is what reaches the web and the mobile client
 * as the code of an error; the clients build the text of the error from the code and its custom data.
 */
enum FolderErrorCode: string
{
	case NameEmpty = 'MAIL_FOLDER_NAME_EMPTY';
	case NameTooLong = 'MAIL_FOLDER_NAME_TOO_LONG';
	case NameDelimiter = 'MAIL_FOLDER_NAME_DELIMITER';
	case Duplicate = 'MAIL_FOLDER_DUPLICATE';
	case DepthLimit = 'MAIL_FOLDER_DEPTH_LIMIT';
	case ParentInvalid = 'MAIL_FOLDER_PARENT_INVALID';
	case System = 'MAIL_FOLDER_SYSTEM';
	case ServerRefused = 'MAIL_FOLDER_SERVER_REFUSED';
	case ServerUnavailable = 'MAIL_FOLDER_SERVER_UNAVAILABLE';
	case AccessDenied = 'MAIL_FOLDER_ACCESS_DENIED';
	case NotMail24 = 'MAIL_FOLDER_NOT_MAIL24';
	case FeatureDisabled = 'MAIL_FOLDER_FEATURE_DISABLED';
	case MailboxBlocked = 'MAIL_FOLDER_MAILBOX_BLOCKED';
	case OperationInProgress = 'MAIL_FOLDER_OPERATION_IN_PROGRESS';

	/** The client offers to repeat the action: the same request may succeed a moment later. */
	public function isRetryable(): bool
	{
		return match ($this)
		{
			self::ServerRefused, self::ServerUnavailable, self::OperationInProgress => true,
			default => false,
		};
	}

	/**
	 * @param array<string, mixed> $customData e.g. serverText and serverCode of a refusal
	 */
	public function toError(array $customData = [], ?string $message = null): Error
	{
		if ($this->isRetryable())
		{
			$customData['retryable'] = true;
		}

		return new Error($message ?? $this->getDefaultMessage(), $this->value, $customData === [] ? null : $customData);
	}

	public function getDefaultMessage(): string
	{
		return match ($this)
		{
			self::NameEmpty => 'The folder name is empty',
			self::NameTooLong => 'The folder name is too long',
			self::NameDelimiter => 'The folder name contains the hierarchy delimiter of the mailbox',
			self::Duplicate => 'A folder with this name already exists',
			self::DepthLimit => 'The folder nesting limit is reached',
			self::ParentInvalid => 'The parent folder is unavailable',
			self::System => 'A system folder cannot be changed',
			self::ServerRefused => 'The mail server refused the folder action',
			self::ServerUnavailable => 'The mail server is unavailable',
			self::AccessDenied => 'Access denied',
			self::NotMail24 => 'Folder management is available for Bitrix24 Mail mailboxes only',
			self::FeatureDisabled => 'Folder management is disabled',
			self::MailboxBlocked => 'The mailbox is blocked or suspended',
			self::OperationInProgress => 'The mailbox is being synchronized, try again later',
		};
	}
}
