<?php

namespace Bitrix\Mail\Helper;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\UserTable;
use Bitrix\Main\Mail\Sender\AdministrativeProvider;
use Bitrix\Main\Mail\Sender\AdministrativeEditor;
use Bitrix\Mail\MailboxTable;
use Bitrix\Mail\Helper\Dto\MailboxConnect\MailboxConnectDTO;
use Bitrix\Mail\Helper\Mailbox\MailboxConnector;

class SmtpSenderEditor
{
	public function getForm(int $senderId): Result
	{
		if (!CurrentUser::get()->isAdmin())
		{
			return $this->error('ACCESS_DENIED');
		}
		try
		{
			$sender = $this->findSender($senderId);
			if ($sender === null)
			{
				return $this->error('SENDER_NOT_FOUND');
			}
			$result = $this->createAdministrativeEditor()->getForm($senderId);
			if (!$result->isSuccess() || !$this->isLinked($sender) || !$this->mailboxExists((int)$sender['parentId']))
			{
				return $result;
			}
			$data = $result->getData();
			$context = $this->linkedContext($sender);
			$restrictions = array_values(array_diff($data['restrictionCodes'], ['LINKED_MAILBOX']));
			$restrictions = array_values(array_unique(array_merge($restrictions, $context['restrictionCodes'])));
			$data['fields'] = array_intersect_key($data['fields'], array_flip(['server', 'port', 'protocol', 'login']));
			$data['allowedOperations'] = $restrictions === [] ? ['save'] : [];
			$data['restrictionCodes'] = $restrictions;

			return (new Result())->setData($data);
		}
		catch (\Throwable)
		{
			return $this->error('SENDER_READ_FAILED');
		}
	}

	public function save(int $senderId, array $patch): Result
	{
		if (!CurrentUser::get()->isAdmin())
		{
			return $this->error('ACCESS_DENIED');
		}
		try
		{
			$sender = $this->findSender($senderId);
			if ($sender === null)
			{
				return $this->error('SENDER_NOT_FOUND');
			}
			if (!$this->isLinked($sender) || !$this->mailboxExists((int)$sender['parentId']))
			{
				return $this->createAdministrativeEditor()->save($senderId, $patch);
			}
			if ($sender['authType'] !== 'password')
			{
				return $this->error($sender['authType'] === 'oauth' ? 'OAUTH_RECONNECT_REQUIRED' : 'UNKNOWN_AUTH_TYPE');
			}
			$context = $this->linkedContext($sender);
			if ($context['restrictionCodes'] !== [])
			{
				return $this->error($context['restrictionCodes'][0]);
			}
			foreach ($patch as $field => $value)
			{
				if (!in_array($field, ['server', 'port', 'protocol', 'login', 'password'], true)
					|| ($field === 'port'
						? !(is_int($value) || (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1))
						: !is_string($value))
					|| ($field === 'protocol' && !in_array($value, ['smtp', 'smtps'], true)))
				{
					return $this->error('INVALID_PATCH');
				}
			}

			return $this->saveLinked($senderId, (int)$sender['parentId'], $patch, $context);
		}
		catch (\Throwable)
		{
			return $this->error('SENDER_SAVE_FAILED');
		}
	}

	protected function createAdministrativeEditor(): AdministrativeEditor
	{
		return new AdministrativeEditor();
	}

	protected function mailboxExists(int $mailboxId): bool
	{
		return (new \Bitrix\Mail\Public\Service\MailboxExistenceService())->exists($mailboxId);
	}

	protected function findSender(int $senderId): ?array
	{
		if ($senderId <= 0)
		{
			return null;
		}
		return $this->createProvider()->getById($senderId);
	}

	protected function createProvider(): AdministrativeProvider
	{
		return new AdministrativeProvider();
	}

	protected function linkedContext(array $sender): array
	{
		$id = (int)$sender['parentId'];
		$mailbox = MailboxTable::query()->setSelect(['ID', 'USER_ID', 'EMAIL', 'ACTIVE'])->where('ID', $id)->fetch();
		$owner = UserTable::query()->setSelect(['ID', 'ACTIVE'])->where('ID', (int)$sender['ownerId'])->fetch();
		$evaluation = (new SmtpSenderAttentionEvaluator())->evaluate($sender, $owner ?: null, $mailbox ?: null);
		$restrictions = array_values(array_diff(
			$evaluation['reasons'],
			['SMTP_AUTH_FAILED', 'SMTP_AUTH_PENDING'],
		));
		if ($mailbox && (int)$mailbox['USER_ID'] !== (int)$sender['ownerId'])
		{
			$restrictions[] = 'OWNER_ACCESS_DENIED';
		}
		if (!MailboxAccess::hasCurrentUserAccessToEditMailbox($id))
		{
			$restrictions[] = 'OWNER_ACCESS_DENIED';
		}
		if ($restrictions !== [])
		{
			return ['restrictionCodes' => array_values(array_unique($restrictions))];
		}
		$canonical = MailboxConnector::getMailboxSender($id, $mailbox['EMAIL'], (int)$mailbox['USER_ID'], readOnly: true);
		if ((int)($canonical['ID'] ?? 0) !== $sender['senderId'])
		{
			return ['restrictionCodes' => ['NONCANONICAL_SENDER']];
		}
		$data = (new MailboxConnector())->getMailboxData($id, withCrmFilterState: false);
		if ($data === null)
		{
			return ['restrictionCodes' => ['MAILBOX_SETTINGS_UNAVAILABLE']];
		}
		if (!empty($data['service']['isOAuth']))
		{
			$restrictions[] = 'OAUTH_RECONNECT_REQUIRED';
		}
		if (!empty($data['service']['smtpLoginAsImap']) || !empty($data['service']['smtpPasswordAsImap']))
		{
			$restrictions[] = 'IMAP_CREDENTIALS_SHARED';
		}
		if (!empty($data['service']['externalCredentials']))
		{
			$restrictions[] = 'MANAGED_CREDENTIALS';
		}

		return ['restrictionCodes' => $restrictions, 'sourceGenerationId' => $data['sourceGenerationId']];
	}

	protected function saveLinked(int $senderId, int $mailboxId, array $patch, array $context): Result
	{
		$patch = $this->removeUnchangedSmtpFields($senderId, $patch);
		if ($patch === [])
		{
			return new Result();
		}
		$dto = new MailboxConnectDTO(
			serverSmtp: $patch['server'] ?? null,
			portSmtp: isset($patch['port']) ? (string)$patch['port'] : null,
			sslSmtp: isset($patch['protocol']) ? $patch['protocol'] === 'smtps' : null,
			loginSmtp: $patch['login'] ?? null,
			passwordSMTP: ($patch['password'] ?? '') !== '' ? $patch['password'] : null,
		);
		$connector = new MailboxConnector();
		$response = $connector->updateMailbox(
			$mailboxId,
			$dto,
			expectedSourceGenerationId: $context['sourceGenerationId'],
			hasExpectedSourceGenerationId: true,
			expectedSenderId: $senderId,
		);

		return $response !== [] && $connector->getErrors() === [] ? new Result() : $this->error('LINKED_SAVE_FAILED');
	}

	private function removeUnchangedSmtpFields(int $senderId, array $patch): array
	{
		if (($patch['password'] ?? null) === '')
		{
			unset($patch['password']);
		}

		$current = method_exists(\Bitrix\Main\Mail\Sender::class, 'getById')
			? \Bitrix\Main\Mail\Sender::getById($senderId)
			: null;
		$smtp = is_array($current['OPTIONS']['smtp'] ?? null) ? $current['OPTIONS']['smtp'] : [];
		foreach ($patch as $field => $value)
		{
			$currentValue = $smtp[$field] ?? null;
			if ($field === 'port' ? (int)$value === (int)$currentValue : $value === $currentValue)
			{
				unset($patch[$field]);
			}
		}

		return $patch;
	}

	private function isLinked(array $sender): bool
	{
		return $sender['parentModuleId'] === 'mail' && $sender['parentId'] > 0;
	}

	private function error(string $code): Result
	{
		return (new Result())->addError(new Error('SMTP sender operation failed.', $code));
	}
}
