<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Agent;

use Bitrix\Mail\Helper\Config\Feature;
use Bitrix\Mail\Internal\Service\Sender\Avatar\SenderAvatarMessageIndex;
use Bitrix\Mail\Internal\Service\Sender\Avatar\SenderAvatarMessageScanner;
use Bitrix\Mail\Internals\SenderAvatarMessageTable;
use Bitrix\Mail\MailboxTable;
use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;

/**
 * Fills the index of the grounding messages on demand: registered when a page asks for pairs, removes itself
 * once the queue is empty. Every pair takes one scanner step per run, within the row and time budgets. The batch
 * of the oldest requests chooses the mailboxes; each of them takes along all of its other pending pairs, read page
 * by page, and the pairs of one mailbox are prepared together, so they read the portions of the mailbox once.
 */
final class SenderAvatarMessageIndexAgent
{
	public const INTERVAL = 30;
	public const PAIRS_PER_RUN = 20;
	public const PAIRS_PER_MAILBOX = 200;
	public const TIME_BUDGET = 5;

	private const DEPENDENCIES = [
		'isEnabled',
		'fetchPending',
		'fetchMailboxPending',
		'findActiveMailboxIds',
		'prepare',
		'step',
		'saveScan',
		'delete',
		'postpone',
		'now',
		'log',
		'isScheduled',
		'schedule',
	];

	/** @var array<string, \Closure> */
	private static array $overrides = [];
	private static bool $scheduleChecked = false;
	private static ?SenderAvatarMessageScanner $scanner = null;

	public static function getName(): string
	{
		return self::class . '::run();';
	}

	public static function run(): string
	{
		if (!self::call('isEnabled'))
		{
			return '';
		}

		$rows = self::call('fetchPending', self::PAIRS_PER_RUN);
		if ($rows === [])
		{
			return '';
		}

		$mailboxIds = array_values(array_unique(array_map(
			static fn(array $row): int => (int)$row['MAILBOX_ID'],
			$rows,
		)));
		$activeMailboxIds = array_fill_keys(self::call('findActiveMailboxIds', $mailboxIds), true);

		$orphanIds = [];
		$rowsByMailbox = [];
		foreach ($rows as $row)
		{
			$mailboxId = (int)$row['MAILBOX_ID'];
			if (isset($activeMailboxIds[$mailboxId]))
			{
				$rowsByMailbox[$mailboxId][] = $row;
			}
			else
			{
				$orphanIds[] = (int)$row['ID'];
			}
		}

		$pendingLeft = false;
		$mailboxQueueFull = false;
		$stored = false;
		$startedAt = self::call('now');
		$isOutOfTime = static fn(): bool => self::call('now') - $startedAt >= self::TIME_BUDGET;
		foreach ($rowsByMailbox as $mailboxId => $mailboxRows)
		{
			$prepared = [];
			if (!$isOutOfTime())
			{
				$mailboxRows = self::withMailboxPending($mailboxId, $mailboxRows, $mailboxQueueFull, $isOutOfTime);
				$prepared = self::prepare($mailboxRows, $isOutOfTime);
			}

			foreach ($mailboxRows as $row)
			{
				// The writes take the budget too: a pair left out keeps its stored cursor and goes on in the next
				// run. The first prepared pair is stored anyway, so a run whose reading took the whole budget
				// still moves the queue on.
				if ($isOutOfTime() && ($stored || !isset($prepared[(int)$row['ID']])))
				{
					$pendingLeft = true;

					continue;
				}

				$stored = true;

				try
				{
					$fields = self::call('step', $row);
					self::call('saveScan', (int)$row['ID'], $fields);
					if (($fields['STATE'] ?? null) !== SenderAvatarMessageTable::STATE_READY)
					{
						$pendingLeft = true;
					}
				}
				catch (\Throwable $exception)
				{
					self::call('log', $exception);
					$pendingLeft = true;
					self::postpone((int)$row['ID']);
				}
			}
		}

		if ($orphanIds !== [])
		{
			try
			{
				self::call('delete', $orphanIds);
			}
			catch (\Throwable $exception)
			{
				self::call('log', $exception);
			}
		}

		if (!$pendingLeft && ($mailboxQueueFull || count($rows) >= self::PAIRS_PER_RUN))
		{
			$pendingLeft = self::call('fetchPending', 1) !== [];
		}

		return $pendingLeft ? self::getName() : '';
	}

	/**
	 * Registers the agent unless it is already there. Asked at most once per process.
	 */
	public static function ensureScheduled(): void
	{
		if (self::$scheduleChecked || !self::call('isEnabled'))
		{
			return;
		}

		self::$scheduleChecked = true;
		if (!self::call('isScheduled', self::getName()))
		{
			self::call('schedule', self::getName());
		}
	}

	/**
	 * Test seam: replaces the named dependencies; null restores the defaults and the per-process schedule check.
	 *
	 * @param array<string, \Closure>|null $overrides
	 */
	public static function useDependencies(?array $overrides): void
	{
		self::$overrides = array_intersect_key($overrides ?? [], array_flip(self::DEPENDENCIES));
		self::$scheduleChecked = false;
		self::$scanner = null;
	}

	/**
	 * Adds the other pending pairs of the mailbox to those of the batch, so that one walk serves them all:
	 * a pair left out would later start its own walk from the top of the mailbox. The pairs are read page
	 * by page while the time lasts. A failed read leaves the mailbox with the pairs read so far.
	 */
	private static function withMailboxPending(
		int $mailboxId,
		array $rows,
		bool &$queueFull,
		\Closure $isOutOfTime,
	): array
	{
		$ids = array_fill_keys(array_map(static fn(array $row): int => (int)$row['ID'], $rows), true);
		$afterId = 0;
		do
		{
			try
			{
				$page = self::call('fetchMailboxPending', $mailboxId, self::PAIRS_PER_MAILBOX, $afterId);
			}
			catch (\Throwable $exception)
			{
				self::call('log', $exception);

				return $rows;
			}

			$lastId = $afterId;
			foreach ($page as $row)
			{
				$id = (int)$row['ID'];
				$lastId = max($lastId, $id);
				if (!isset($ids[$id]))
				{
					$ids[$id] = true;
					$rows[] = $row;
				}
			}

			$full = count($page) >= self::PAIRS_PER_MAILBOX;
			// A page that does not move the cursor cannot bring new pairs.
			$moved = $lastId > $afterId;
			$afterId = $lastId;
		}
		while ($full && $moved && !$isOutOfTime());

		$queueFull = $queueFull || $full;

		return $rows;
	}

	/**
	 * A failed preparation leaves the pairs to their own steps: each of them then reads the mailbox alone.
	 *
	 * @return array<int, true> Ids of the prepared pairs.
	 */
	private static function prepare(array $rows, \Closure $isOutOfTime): array
	{
		try
		{
			$ids = self::call('prepare', $rows, $isOutOfTime);
		}
		catch (\Throwable $exception)
		{
			self::call('log', $exception);

			return [];
		}

		return is_array($ids) ? array_fill_keys(array_map('intval', $ids), true) : [];
	}

	/**
	 * A pair whose step failed goes to the end of the queue, so a pair that fails every time does not take
	 * the head of each batch from the pairs behind it.
	 */
	private static function postpone(int $id): void
	{
		try
		{
			self::call('postpone', $id);
		}
		catch (\Throwable $exception)
		{
			self::call('log', $exception);
		}
	}

	private static function call(string $name, mixed ...$arguments): mixed
	{
		$dependency = self::$overrides[$name] ?? self::defaultDependency($name);

		return $dependency(...$arguments);
	}

	private static function defaultDependency(string $name): \Closure
	{
		return match ($name)
		{
			'isEnabled' => Feature::isSenderAvatarAvailable(...),
			'fetchPending' => (new SenderAvatarMessageIndex())->fetchPending(...),
			'fetchMailboxPending' => (new SenderAvatarMessageIndex())->fetchPendingOfMailbox(...),
			'findActiveMailboxIds' => self::findActiveMailboxIds(...),
			// One scanner serves both, so that a step hands out what the preparation of its mailbox found.
			'prepare' => self::scanner()->prepare(...),
			'step' => self::scanner()->step(...),
			'saveScan' => (new SenderAvatarMessageIndex())->saveScan(...),
			'delete' => (new SenderAvatarMessageIndex())->delete(...),
			'postpone' => static function (int $id): void {
				SenderAvatarMessageTable::update($id, ['DATE_REQUEST' => new DateTime()]);
			},
			'now' => static fn(): float => microtime(true),
			'log' => static fn(\Throwable $exception) => Application::getInstance()
				->getExceptionHandler()
				->writeToLog($exception),
			'isScheduled' => static fn(string $agentName): bool => (bool)\CAgent::GetList(
				[],
				['NAME' => $agentName],
			)->Fetch(),
			'schedule' => static function (string $agentName): void {
				\CAgent::AddAgent($agentName, 'mail', 'N', self::INTERVAL);
			},
		};
	}

	private static function scanner(): SenderAvatarMessageScanner
	{
		return self::$scanner ??= new SenderAvatarMessageScanner();
	}

	/**
	 * @param int[] $mailboxIds
	 * @return int[]
	 */
	private static function findActiveMailboxIds(array $mailboxIds): array
	{
		if ($mailboxIds === [])
		{
			return [];
		}

		$rows = MailboxTable::query()
			->setSelect(['ID'])
			->whereIn('ID', $mailboxIds)
			->where('ACTIVE', 'Y')
			->fetchAll()
		;

		return array_map(static fn(array $row): int => (int)$row['ID'], $rows);
	}
}
