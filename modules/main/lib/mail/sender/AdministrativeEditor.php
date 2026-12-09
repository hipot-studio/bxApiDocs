<?php

namespace Bitrix\Main\Mail\Sender;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Mail;
use Bitrix\Main\Mail\Internal\SenderTable;
use Bitrix\Main\Mail\Smtp\AuthCheckResult;
use Bitrix\Main\Result;

class AdministrativeEditor
{
	private const FIELDS = ['email', 'name', 'isPublic', 'server', 'port', 'protocol', 'login', 'password'];

	/**
	 * Returns only editable values and applicable operations, never stored credentials.
	 *
	 * @param int $senderId Sender primary key.
	 * @return Result
	 */
	public function getForm(int $senderId): Result
	{
		if (!CurrentUser::get()->isAdmin())
		{
			return $this->error('ACCESS_DENIED', 'Access denied.');
		}

		try
		{
			$row = $senderId > 0 ? $this->readSender($senderId) : null;
			if ($row === null || !is_array($row['OPTIONS']['smtp'] ?? null) || $row['OPTIONS']['smtp'] === [])
			{
				return $this->error('SENDER_NOT_FOUND', 'Sender not found.');
			}

			$smtp = $row['OPTIONS']['smtp'];
			$restrictions = $this->getRestrictions($row);
			$fields = [
				'email' => is_string($row['EMAIL'] ?? null) ? $row['EMAIL'] : '',
				'name' => is_string($row['NAME'] ?? null) ? $row['NAME'] : '',
				'isPublic' => (bool)($row['IS_PUBLIC'] ?? false),
			];
			foreach (['server', 'protocol', 'login'] as $field)
			{
				$fields[$field] = is_string($smtp[$field] ?? null) ? $smtp[$field] : '';
			}
			$fields['port'] = is_scalar($smtp['port'] ?? null) ? (int)$smtp['port'] : 0;

			return (new Result())->setData([
				'senderId' => $senderId,
				'authType' => $this->getAuthType($smtp),
				'fields' => $fields,
				'allowedOperations' => $restrictions === [] ? ['save'] : [],
				'restrictionCodes' => $restrictions,
			]);
		}
		catch (\Throwable)
		{
			return $this->error('SENDER_READ_FAILED', 'Cannot read sender.');
		}
	}

	/**
	 * Saves an independent or orphaned password sender using native validation, encryption and cache cleanup.
	 *
	 * @param int $senderId Sender primary key.
	 * @param array $patch Whitelisted form fields; omitted or empty password keeps the stored secret.
	 * @return Result
	 */
	public function save(int $senderId, array $patch): Result
	{
		if (!CurrentUser::get()->isAdmin())
		{
			return $this->error('ACCESS_DENIED', 'Access denied.');
		}

		try
		{
			$row = $senderId > 0 ? $this->readSender($senderId) : null;
			if ($row === null || !is_array($row['OPTIONS']['smtp'] ?? null) || $row['OPTIONS']['smtp'] === [])
			{
				return $this->error('SENDER_NOT_FOUND', 'Sender not found.');
			}
			$restrictions = $this->getRestrictions($row);
			if ($restrictions !== [])
			{
				return $this->error($restrictions[0], 'Sender cannot be edited by this operation.');
			}
			if (!$this->isValidPatch($patch))
			{
				return $this->error('INVALID_PATCH', 'Invalid sender settings.');
			}

			$email = $patch['email'] ?? $row['EMAIL'];
			$name = $patch['name'] ?? ($row['NAME'] ?? '');
			$address = new Mail\Address($email);
			if (!$address->validate() || !Mail\Sender::checkSenderNameCharacters($name)->isSuccess())
			{
				return $this->error('INVALID_PATCH', 'Invalid sender settings.');
			}

			$smtp = $row['OPTIONS']['smtp'];
			foreach (['server', 'port', 'protocol', 'login', 'password'] as $field)
			{
				if (array_key_exists($field, $patch) && !($field === 'password' && $patch[$field] === ''))
				{
					$smtp[$field] = $patch[$field];
				}
			}
			$authState = new AuthStateService();
			$baseline = $authState->captureNativeSaveBaseline(
				$senderId,
				$row['OPTIONS']['smtpGeneration'] ?? AuthStateService::LEGACY_GENERATION,
			);
			$observed = AuthCheckResult::Unknown;
			if (!$this->prepareSmtp($smtp, $observed)->isSuccess())
			{
				return $this->error('SMTP_VALIDATION_FAILED', 'SMTP settings could not be validated.');
			}

			$options = $row['OPTIONS'];
			$options['smtp'] = $smtp;
			$writtenGeneration = null;
			$result = $this->updateSender($senderId, [
				'EMAIL' => $address->getEmail(),
				'NAME' => $name,
				'IS_PUBLIC' => (int)($patch['isPublic'] ?? $row['IS_PUBLIC']),
				'OPTIONS' => $options,
			], $writtenGeneration, [
				'moduleId' => is_string($row['PARENT_MODULE_ID'] ?? null) ? $row['PARENT_MODULE_ID'] : '',
				'id' => isset($row['PARENT_ID']) ? (int)$row['PARENT_ID'] : null,
			]);
			if (!$result->isSuccess())
			{
				return $this->error('SENDER_SAVE_FAILED', 'Cannot save sender.');
			}
			if (
				$smtp !== $row['OPTIONS']['smtp']
				&& $baseline !== null
				&& $observed !== AuthCheckResult::Unknown
				&& $writtenGeneration !== null
			)
			{
				try
				{
					$authState->recordNativeSave($senderId, $writtenGeneration, $smtp, $observed, $baseline);
				}
				catch (\Throwable)
				{
				}
			}
		}
		catch (\Throwable)
		{
			return $this->error('SENDER_SAVE_FAILED', 'Cannot save sender.');
		}

		return new Result();
	}

	protected function readSender(int $senderId): ?array
	{
		return SenderTable::getByPrimary($senderId)->fetch() ?: null;
	}

	protected function prepareSmtp(array &$smtp, ?AuthCheckResult &$observed = null): Result
	{
		return Mail\Sender::prepareSmtpConfigForSender($smtp, $observed);
	}

	protected function updateSender(
		int $senderId,
		array $fields,
		?string &$writtenGeneration = null,
		?array $expectedParent = null,
	): Result
	{
		return SenderTable::update(
			$senderId,
			$fields,
			$writtenGeneration,
			$expectedParent,
			function (array $current): bool {
				return ($current['PARENT_MODULE_ID'] ?? '') !== 'mail'
					|| (int)($current['PARENT_ID'] ?? 0) <= 0
					|| $this->isMailboxMissing((int)$current['PARENT_ID']);
			},
		);
	}

	protected function isMailboxMissing(int $mailboxId): bool
	{
		if (!\Bitrix\Main\Loader::includeModule('mail')
			|| !class_exists(\Bitrix\Mail\Public\Service\MailboxExistenceService::class))
		{
			return false;
		}

		return !(new \Bitrix\Mail\Public\Service\MailboxExistenceService())->exists($mailboxId);
	}

	private function getAuthType(array $smtp): string
	{
		$isOauth = array_key_exists('isOauth', $smtp) ? $smtp['isOauth'] : false;
		if (in_array($isOauth, [true, 1, '1'], true))
		{
			return 'oauth';
		}
		if (in_array($isOauth, [false, 0, '0'], true))
		{
			return 'password';
		}

		return 'unknown';
	}

	private function getRestrictions(array $row): array
	{
		$restrictions = [];
		if (
			($row['PARENT_MODULE_ID'] ?? '') === 'mail'
			&& (int)($row['PARENT_ID'] ?? 0) > 0
			&& !$this->isMailboxMissing((int)$row['PARENT_ID'])
		)
		{
			$restrictions[] = 'LINKED_MAILBOX';
		}
		$authType = $this->getAuthType($row['OPTIONS']['smtp']);
		if ($authType !== 'password')
		{
			$restrictions[] = $authType === 'oauth' ? 'OAUTH_RECONNECT_REQUIRED' : 'UNKNOWN_AUTH_TYPE';
		}
		if (!empty($row['OPTIONS']['smtp']['encrypted']))
		{
			$restrictions[] = 'CREDENTIALS_UNAVAILABLE';
		}

		return $restrictions;
	}

	private function isValidPatch(array $patch): bool
	{
		foreach ($patch as $field => $value)
		{
			if (!in_array($field, self::FIELDS, true))
			{
				return false;
			}
			if ($field === 'isPublic')
			{
				if (!is_bool($value))
				{
					return false;
				}
			}
			elseif ($field === 'port')
			{
				if (!(is_int($value) || (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1)))
				{
					return false;
				}
			}
			elseif (!is_string($value))
			{
				return false;
			}
			if ($field === 'protocol' && !in_array($value, ['smtp', 'smtps'], true))
			{
				return false;
			}
		}

		return true;
	}

	private function error(string $code, string $message): Result
	{
		return (new Result())->addError(new Error($message, $code));
	}
}
