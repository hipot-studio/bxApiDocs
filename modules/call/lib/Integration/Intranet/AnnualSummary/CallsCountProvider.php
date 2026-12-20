<?php

declare(strict_types=1);

namespace Bitrix\Call\Integration\Intranet\AnnualSummary;

use Bitrix\Call\Model\CallTable;
use Bitrix\Call\Model\CallUserTable;
use Bitrix\Intranet\Internal\Entity\AnnualSummary\Summary;
use Bitrix\Intranet\Public\Provider\AnnualSummary\SummaryProviderInterface;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Entity\EntityCollection;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Type\Date;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

if (!Loader::includeModule('intranet'))
{
	return;
}

/**
 * Calls a person joined: the annual summary card "how many calls they had in the year".
 *
 * A call counts for a person when the person entered it (b_call_user.FIRST_JOINED is set), whatever
 * the type of the call; an invitation that was never answered is not a call they had. The call date
 * is b_call_session.START_DATE inside the half open period the collector passes.
 *
 * The states of the card are the ones of {@see ParsedCallsProvider}: no value row when the person
 * has no participation in a call of the period, a zero when they were invited to calls of the
 * period but entered none, and the *_error row alone when the batch failed to calculate.
 */
class CallsCountProvider implements SummaryProviderInterface
{
	public const PROVIDER_ID = 'call.calls_count';
	/** Flag row: 1 means the batch failed to calculate, so no value row exists for these people. */
	public const ERROR_ID = self::PROVIDER_ID . '_error';

	/**
	 * The batch of {@see ParsedCallsProvider::USER_LIMIT}. From eq_range_index_dive_limit ids on (by
	 * default 200 on MySQL 5.7.4+ and 8.x, 10 on 5.6) the optimizer estimates the IN list by the index
	 * statistics and picks one of two plans. Led by IX_CALL_USER_USER_CALL, the read goes through the
	 * whole participation history of the people of the batch and the size is the lever; led by a scan
	 * of b_call_session, a smaller batch still at the limit or above only adds scans, and the lever is
	 * a batch below the limit or a CALL_ID bound for the start of the period.
	 */
	public const USER_LIMIT = 500;

	private const LOGGER_ID = 'call.annual_summary_provider';

	private int $lastUserId = 0;
	private readonly LoggerInterface $logger;

	public function __construct(
		private readonly Date $from,
		private readonly Date $to,
		?LoggerInterface $logger = null,
	)
	{
		$this->logger = $logger ?? (new LoggerFactory())->createById(self::LOGGER_ID) ?? new NullLogger();
	}

	public function getId(): string
	{
		return self::PROVIDER_ID;
	}

	public function getUserIdLimit(): int
	{
		return self::USER_LIMIT;
	}

	public function getLastUserId(): int
	{
		return $this->lastUserId;
	}

	public function provide(array $userIds): EntityCollection
	{
		if ($userIds === [])
		{
			return new EntityCollection();
		}

		$userIds = array_map(static fn ($userId): int => (int)$userId, $userIds);
		// Known before the query: the collector moves on by this cursor, so a failed batch must not
		// restart the traversal of the portal.
		$this->lastUserId = max($userIds);

		try
		{
			$counts = $this->countByUsers($userIds);

			return $this->buildCollection($userIds, $counts);
		}
		catch (Throwable $throwable)
		{
			$this->logger->error('Failed to provide annual summary of {providerId} for {from} - {to}: {exception}', [
				'providerId' => self::PROVIDER_ID,
				'from' => $this->from->format('Y-m-d'),
				'to' => $this->to->format('Y-m-d'),
				'userIds' => $userIds,
				'exception' => $throwable,
			]);

			return $this->buildErrorCollection($userIds);
		}
	}

	/**
	 * @param int[] $userIds
	 * @param array<int, int> $counts
	 */
	private function buildCollection(array $userIds, array $counts): EntityCollection
	{
		$collection = new EntityCollection();
		foreach ($userIds as $userId)
		{
			// No participation in a call of the period: the absent row is the no-data state of the card.
			if (!isset($counts[$userId]))
			{
				continue;
			}

			$collection->add(new Summary($userId, self::PROVIDER_ID, $counts[$userId]));
		}

		return $collection;
	}

	/**
	 * @param int[] $userIds
	 */
	private function buildErrorCollection(array $userIds): EntityCollection
	{
		$collection = new EntityCollection();
		foreach ($userIds as $userId)
		{
			$collection->add(new Summary($userId, self::ERROR_ID, 1));
		}

		return $collection;
	}

	/**
	 * One grouped query per batch: a person is a group when they have a participation in a call of
	 * the period, and the value is the calls of the period they joined.
	 *
	 * A clone of a call (a change of the provider, a 1-1 call moved into a group one) continues the
	 * meeting of its parent: a joined call counts only when the person did not join its parent. So a
	 * chain of clones joined throughout is one meeting, and so is joining the clone alone.
	 *
	 * @param int[] $userIds
	 * @return array<int, int>
	 */
	protected function countByUsers(array $userIds): array
	{
		$result = CallUserTable::query()
			->registerRuntimeField(new Reference(
				'CALL',
				CallTable::class,
				Join::on('this.CALL_ID', 'ref.ID'),
				['join_type' => Join::TYPE_INNER],
			))
			->registerRuntimeField(new Reference(
				'PARENT_ENTRY',
				CallUserTable::class,
				Join::on('this.CALL.PARENT_ID', 'ref.CALL_ID')
					->whereColumn('this.USER_ID', 'ref.USER_ID')
					->whereNotNull('ref.FIRST_JOINED'),
				['join_type' => Join::TYPE_LEFT],
			))
			->setSelect([
				'USER_ID',
				new ExpressionField(
					'JOINED_CALLS',
					'COUNT(CASE WHEN %s IS NOT NULL AND %s IS NULL THEN 1 END)',
					['FIRST_JOINED', 'PARENT_ENTRY.CALL_ID'],
				),
			])
			->whereIn('USER_ID', $userIds)
			->where('CALL.START_DATE', '>=', $this->from)
			->where('CALL.START_DATE', '<', $this->to)
			->setGroup(['USER_ID'])
			->exec()
		;

		$counts = [];
		while ($row = $result->fetch())
		{
			$counts[(int)$row['USER_ID']] = (int)$row['JOINED_CALLS'];
		}

		return $counts;
	}
}
