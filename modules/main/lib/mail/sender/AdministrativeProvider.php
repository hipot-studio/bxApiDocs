<?php

namespace Bitrix\Main\Mail\Sender;

use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Mail\Internal\SenderTable;
use Bitrix\Main\ORM\Fields\ExpressionField;

class AdministrativeProvider
{
	/**
	 * Streams redacted SMTP sender coordinates in ascending ID order.
	 *
	 * @param int $chunkSize Maximum number of records read at once.
	 * @return iterable<array{senderId:int,email:string,ownerId:int,parentModuleId:string,parentId:?int,authType:string}>
	 */
	public function iterate(int $chunkSize = 300): iterable
	{
		if (!CurrentUser::get()->isAdmin())
		{
			throw new AccessDeniedException();
		}

		$chunkSize = max(1, min(300, $chunkSize));
		$lastId = 0;
		do
		{
			$rows = $this->fetchChunk($lastId, $chunkSize);
			foreach ($rows as $row)
			{
				$lastId = (int)$row['ID'];
				$sender = $this->project($row);
				if ($sender !== null)
				{
					yield $sender;
				}
			}
		}
		while (count($rows) === $chunkSize);
	}

	/**
	 * Returns a redacted SMTP sender projection for one exact ID.
	 *
	 * @param int $senderId Sender registry ID.
	 * @return array{senderId:int,email:string,ownerId:int,parentModuleId:string,parentId:?int,authType:string}|null
	 */
	public function getById(int $senderId): ?array
	{
		if (!CurrentUser::get()->isAdmin())
		{
			throw new AccessDeniedException();
		}
		if ($senderId <= 0)
		{
			return null;
		}
		$row = $this->fetchById($senderId);

		return $row === null ? null : $this->project($row);
	}

	/**
	 * Reads one bounded raw-ID page of redacted SMTP senders linked to mailboxes.
	 * The cursor follows raw rows so non-SMTP rows cannot hide later SMTP senders.
	 *
	 * @param int[] $mailboxIds Positive mailbox IDs, at most 100 unique values.
	 * @return array{items:array<array{senderId:int,email:string,ownerId:int,parentModuleId:string,parentId:?int,authType:string}>,nextAfterSenderId:?int}
	 */
	public function getLinkedToMailboxes(array $mailboxIds, int $afterSenderId = 0, int $limit = 300): array
	{
		if (!CurrentUser::get()->isAdmin())
		{
			throw new AccessDeniedException();
		}
		foreach ($mailboxIds as $mailboxId)
		{
			if (!is_int($mailboxId) || $mailboxId <= 0)
			{
				throw new \InvalidArgumentException('Invalid mailbox ID.');
			}
		}
		$mailboxIds = array_values(array_unique($mailboxIds));
		if (count($mailboxIds) > 100 || $afterSenderId < 0)
		{
			throw new \InvalidArgumentException('Invalid linked sender page parameters.');
		}
		if ($mailboxIds === [])
		{
			return ['items' => [], 'nextAfterSenderId' => null];
		}

		$limit = max(1, min(300, $limit));
		$rows = $this->fetchLinkedChunk($mailboxIds, $afterSenderId, $limit);
		$items = [];
		foreach ($rows as $row)
		{
			$sender = $this->project($row);
			if ($sender !== null)
			{
				$items[] = $sender;
			}
		}

		return [
			'items' => $items,
			'nextAfterSenderId' => count($rows) === $limit ? (int)end($rows)['ID'] : null,
		];
	}

	protected function fetchById(int $senderId): ?array
	{
		$row = SenderTable::query()
			->setSelect(['ID', 'EMAIL', 'USER_ID', 'PARENT_MODULE_ID', 'PARENT_ID', 'ADMIN_RAW_OPTIONS'])
			->registerRuntimeField(new ExpressionField('ADMIN_RAW_OPTIONS', '%s', ['OPTIONS']))
			->where('ID', $senderId)
			->setLimit(1)
			->fetch()
		;

		return $row ?: null;
	}

	private function project(array $row): ?array
	{
		$options = $this->decodeOptions($row['ADMIN_RAW_OPTIONS'] ?? null);
		$smtp = $options['smtp'] ?? null;
		if (!is_array($smtp) || $smtp === [])
		{
			return null;
		}

		$isOauth = array_key_exists('isOauth', $smtp) ? $smtp['isOauth'] : false;
		$authType = 'unknown';
		if (in_array($isOauth, [true, 1, '1'], true))
		{
			$authType = 'oauth';
		}
		elseif (in_array($isOauth, [false, 0, '0'], true))
		{
			$authType = 'password';
		}

		return [
			'senderId' => (int)$row['ID'],
			'email' => is_string($row['EMAIL'] ?? null) ? $row['EMAIL'] : '',
			'ownerId' => (int)($row['USER_ID'] ?? 0),
			'parentModuleId' => is_string($row['PARENT_MODULE_ID'] ?? null) ? $row['PARENT_MODULE_ID'] : '',
			'parentId' => isset($row['PARENT_ID']) ? (int)$row['PARENT_ID'] : null,
			'authType' => $authType,
		];
	}

	protected function fetchChunk(int $afterId, int $limit): array
	{
		return SenderTable::query()
			->setSelect(['ID', 'EMAIL', 'USER_ID', 'PARENT_MODULE_ID', 'PARENT_ID', 'ADMIN_RAW_OPTIONS'])
			->registerRuntimeField(new ExpressionField('ADMIN_RAW_OPTIONS', '%s', ['OPTIONS']))
			->where('ID', '>', $afterId)
			->setOrder(['ID' => 'ASC'])
			->setLimit($limit)
			->fetchAll()
		;
	}

	protected function fetchLinkedChunk(array $mailboxIds, int $afterSenderId, int $limit): array
	{
		return SenderTable::query()
			->setSelect(['ID', 'EMAIL', 'USER_ID', 'PARENT_MODULE_ID', 'PARENT_ID', 'ADMIN_RAW_OPTIONS'])
			->registerRuntimeField(new ExpressionField('ADMIN_RAW_OPTIONS', '%s', ['OPTIONS']))
			->whereIn('PARENT_ID', $mailboxIds)
			->where('PARENT_MODULE_ID', 'mail')
			->where('ID', '>', $afterSenderId)
			->setOrder(['ID' => 'ASC'])
			->setLimit($limit)
			->fetchAll()
		;
	}

	private function decodeOptions(mixed $value): array
	{
		if (!is_string($value))
		{
			return [];
		}

		try
		{
			$options = @SenderTable::getEntity()->getField('OPTIONS')->decode($value);

			return is_array($options) ? $options : [];
		}
		catch (\Throwable)
		{
			return [];
		}
	}
}
