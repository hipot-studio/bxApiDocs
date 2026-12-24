<?php

declare(strict_types=1);

namespace Bitrix\Mail\Helper\Mailbox;

use Bitrix\Mail\Internals\MailEntityOptionsTable;
use Bitrix\Mail\MailboxTable;
use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;

class OAuthEpisodeStore
{
	private const PROPERTIES = [
		'episodeKey' => 'OAUTH_EPISODE',
		'revision' => 'OAUTH_REVISION',
		'category' => 'OAUTH_CATEGORY',
		'reasonCode' => 'OAUTH_REASON',
		'firstFailureAt' => 'OAUTH_FIRST_FAILURE',
		'deadlineAt' => 'OAUTH_DEADLINE',
		'lastSuccessAt' => 'OAUTH_LAST_SUCCESS',
		'credentialEpoch' => 'OAUTH_CREDENTIAL_EPOCH',
		'attemptSequence' => 'OAUTH_ATTEMPT_SEQUENCE',
		'recoveryPending' => 'OAUTH_RECOVERY_PENDING',
		'recovering' => 'OAUTH_RECOVERING',
	];

	public function read(int $mailboxId): array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$state = [
				'episodeKey' => null,
				'revision' => 0,
				'category' => null,
				'reasonCode' => null,
				'firstFailureAt' => null,
				'deadlineAt' => null,
				'lastSuccessAt' => null,
				'credentialEpoch' => 0,
				'attemptSequence' => 0,
				'recoveryPending' => false,
				'recovering' => false,
			];
			$keys = array_flip(self::PROPERTIES);
			$rows = MailEntityOptionsTable::getList([
				'select' => ['PROPERTY_NAME', 'VALUE'],
				'filter' => [
					'=MAILBOX_ID' => $mailboxId,
					'=ENTITY_TYPE' => 'MAILBOX',
					'=ENTITY_ID' => (string)$mailboxId,
					'=PROPERTY_NAME' => array_values(self::PROPERTIES),
				],
			]);
			while ($row = $rows->fetch())
			{
				$key = $keys[$row['PROPERTY_NAME']];
				$value = $row['VALUE'];
				if (in_array($key, ['recoveryPending', 'recovering'], true))
				{
					$value = $value === 'Y';
				}
				elseif (!in_array($key, ['episodeKey', 'category', 'reasonCode'], true))
				{
					$value = (int)$value;
				}
				$state[$key] = $value;
			}

			return $state;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function saveWithinTransaction(int $mailboxId, array $state): void
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$stored = MailEntityOptionsTable::getList([
				'select' => ['PROPERTY_NAME', 'VALUE'],
				'filter' => [
					'=MAILBOX_ID' => $mailboxId,
					'=ENTITY_TYPE' => 'MAILBOX',
					'=ENTITY_ID' => (string)$mailboxId,
					'=PROPERTY_NAME' => array_values(self::PROPERTIES),
				],
			])->fetchAll();
			$values = array_column($stored, 'VALUE', 'PROPERTY_NAME');
			foreach (self::PROPERTIES as $key => $property)
			{
				$primary = $this->primary($mailboxId) + ['PROPERTY_NAME' => $property];
				$value = $state[$key] ?? null;
				$exists = array_key_exists($property, $values);
				if ($value === null || $value === false)
				{
					if ($exists)
					{
						$this->check(MailEntityOptionsTable::delete($primary));
					}
					continue;
				}
				$value = $value === true ? 'Y' : (string)$value;
				if ($exists && $values[$property] === $value)
				{
					continue;
				}
				$fields = [
					'VALUE' => $value,
					'DATE_INSERT' => new DateTime(),
				];
				$this->check($exists
					? MailEntityOptionsTable::update($primary, $fields)
					: MailEntityOptionsTable::add($primary + $fields));
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function deleteReceiptsWithinTransaction(int $mailboxId, string $episodeKey): void
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$rows = MailEntityOptionsTable::getList([
				'filter' => ['=MAILBOX_ID' => $mailboxId, '=ENTITY_TYPE' => 'USER'],
			]);
			while ($row = $rows->fetch())
			{
				$matchesEpisode = str_ends_with($row['ENTITY_ID'], ':' . $episodeKey)
					|| ($row['VALUE'] === $episodeKey && preg_match('/^[a-f0-9]{32}$/D', $row['ENTITY_ID']) === 1);
				if (!$matchesEpisode || !preg_match('/^OAUTH_(SEEN|CLICK)_/', $row['PROPERTY_NAME']))
				{
					continue;
				}
				$this->check(MailEntityOptionsTable::delete(array_intersect_key($row, array_flip([
					'MAILBOX_ID', 'ENTITY_TYPE', 'ENTITY_ID', 'PROPERTY_NAME',
				]))));
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function lockMailboxWithinTransaction(int $mailboxId): ?array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$connection = Application::getConnection();
			$row = $connection->query('SELECT ID FROM b_mail_mailbox WHERE ID = ' . $mailboxId . ' FOR UPDATE')->fetch();

			return $row ? (MailboxTable::getById($mailboxId)->fetch() ?: null) : null;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function saveMailboxWithinTransaction(int $mailboxId, array $fields): void
	{
		if ($fields)
		{
			$this->check(MailboxTable::update($mailboxId, $fields));
		}
	}

	private function primary(int $mailboxId): array
	{
		return ['MAILBOX_ID' => $mailboxId, 'ENTITY_TYPE' => 'MAILBOX', 'ENTITY_ID' => (string)$mailboxId];
	}

	private function check(?\Bitrix\Main\Result $result): void
	{
		if ($result === null || !$result->isSuccess())
		{
			throw new \RuntimeException('OAuth episode persistence failed.');
		}
	}
}
