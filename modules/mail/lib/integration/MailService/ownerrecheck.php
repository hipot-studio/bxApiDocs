<?php

declare(strict_types=1);

namespace Bitrix\Mail\Integration\MailService;

use Bitrix\Mail\MailboxTable;
use Bitrix\MailService\Public\Command\RecheckMailboxOwnerCommand;
use Bitrix\MailService\Public\Provider\OwnerRecheckStatusProvider;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Closure;
use Throwable;

final class OwnerRecheck
{
	private const MAX_MAILBOXES = 100;
	private Closure $isAdministrator;
	private Closure $apiAvailable;

	public function __construct(?Closure $isAdministrator = null, ?Closure $apiAvailable = null)
	{
		$this->isAdministrator = $isAdministrator ?? static function (int $actorId): bool {
			return in_array(1, array_map('intval', (array)\CUser::GetUserGroup($actorId)), true)
				|| (Loader::includeModule('bitrix24') && \CBitrix24::IsPortalAdmin($actorId));
		};
		$this->apiAvailable = $apiAvailable ?? static fn(): bool => Loader::includeModule('mailservice')
			&& class_exists(OwnerRecheckStatusProvider::class) && class_exists(RecheckMailboxOwnerCommand::class);
	}

	public function isAvailable(int $actorId): bool
	{
		try
		{
			return $actorId > 0 && ($this->isAdministrator)($actorId) && ($this->apiAvailable)();
		}
		catch (Throwable)
		{
			return false;
		}
	}

	public function getForMailboxes(array $mailboxIds, int $actorId): Result
	{
		try
		{
			$denial = $this->denial($actorId);
			if ($denial !== null)
			{
				return $denial;
			}
			$ids = $this->mailboxIds($mailboxIds);
			if ($ids === null)
			{
				return $this->failure('owner_recheck_unavailable');
			}
			if ($ids === [])
			{
				return (new Result())->setData(['items' => []]);
			}
			$existing = MailboxTable::query()->setSelect(['ID'])->whereIn('ID', $ids)->fetchAll();
			if (count($existing) !== count($ids))
			{
				return $this->failure('owner_recheck_stale');
			}

			return (new OwnerRecheckStatusProvider())->getForMailboxes($ids, $actorId);
		}
		catch (Throwable)
		{
			return $this->failure('owner_recheck_unavailable');
		}
	}

	public function recheck(int $mailboxId, string $stopToken, int $actorId): Result
	{
		$read = $this->getForMailboxes([$mailboxId], $actorId);
		if (!$read->isSuccess())
		{
			return $read;
		}
		$current = $read->getData()['items'][$mailboxId] ?? null;
		if ($stopToken === '' || strlen($stopToken) > 255 || !is_array($current)
			|| $current['state'] !== 'stopped' || !is_string($current['stopToken'])
			|| !hash_equals($current['stopToken'], $stopToken))
		{
			return $this->failure('owner_recheck_stale');
		}

		try
		{
			return (new RecheckMailboxOwnerCommand())->execute($stopToken, $actorId);
		}
		catch (Throwable)
		{
			return $this->failure('owner_recheck_unavailable');
		}
	}

	private function denial(int $actorId): ?Result
	{
		if ($actorId <= 0 || !($this->isAdministrator)($actorId))
		{
			return $this->failure('owner_recheck_denied');
		}

		return ($this->apiAvailable)() ? null : $this->failure('owner_recheck_unavailable');
	}

	private function mailboxIds(array $values): ?array
	{
		if (count($values) > self::MAX_MAILBOXES)
		{
			return null;
		}
		$ids = [];
		foreach ($values as $value)
		{
			if ((!is_int($value) && (!is_string($value) || !preg_match('/^[1-9][0-9]{0,9}$/D', $value)))
				|| (int)$value <= 0 || (int)$value > 2147483647)
			{
				return null;
			}
			$ids[(int)$value] = (int)$value;
		}

		return array_values($ids);
	}

	private function failure(string $code): Result
	{
		return (new Result())->addError(new Error('Mailbox owner recheck is unavailable.', $code));
	}
}
