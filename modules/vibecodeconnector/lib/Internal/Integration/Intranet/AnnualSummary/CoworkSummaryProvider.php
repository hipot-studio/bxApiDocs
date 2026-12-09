<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\Intranet\AnnualSummary;

use Bitrix\Intranet\Internal\Entity\AnnualSummary\Summary;
use Bitrix\Intranet\Public\Provider\AnnualSummary\SummaryProviderInterface;
use Bitrix\Main\Entity\EntityCollection;
use Bitrix\Main\Type\Date;
use Bitrix\Vibecodeconnector\Internal\Service\AnnualSummary\Cowork\CoworkSummaryService;

class CoworkSummaryProvider implements SummaryProviderInterface
{
	public const PROVIDER_ID = 'vibecodeconnector.cowork';
	public const USER_LIMIT = 100;
	public const ACTIVE_DAYS_ID = 'vibecodeconnector.cowork_active_days';
	public const ACTIVE_MINUTES_ID = 'vibecodeconnector.cowork_active_minutes';
	public const AI_REQUESTS_ID = 'vibecodeconnector.cowork_ai_requests';

	private const COUNTER_SUMMARY_IDS = [
		'activeDays' => self::ACTIVE_DAYS_ID,
		'activeMinutes' => self::ACTIVE_MINUTES_ID,
		'aiRequests' => self::AI_REQUESTS_ID,
	];

	private readonly int $year;
	private readonly CoworkSummaryService $service;
	private int $lastUserId = 0;

	public function __construct(Date $to, ?CoworkSummaryService $service = null)
	{
		$this->year = (int)$to->format('Y');
		$this->service = $service ?? new CoworkSummaryService();
	}

	public function getId(): string
	{
		return self::PROVIDER_ID;
	}

	public function getLastUserId(): int
	{
		return $this->lastUserId;
	}

	public function getUserIdLimit(): int
	{
		return self::USER_LIMIT;
	}

	public function provide(array $userIds): EntityCollection
	{
		$collection = new EntityCollection();
		if ($userIds === [])
		{
			$this->lastUserId = 0;

			return $collection;
		}

		$userIds = array_map(static fn ($userId): int => (int)$userId, $userIds);
		$this->lastUserId = max($userIds);

		$users = $this->service->fetchYear($this->year, $userIds)->getUsers();
		foreach ($userIds as $userId)
		{
			if (!isset($users[$userId]))
			{
				continue;
			}

			foreach (self::COUNTER_SUMMARY_IDS as $counter => $summaryId)
			{
				$collection->add(new Summary($userId, $summaryId, $users[$userId][$counter]));
			}
		}

		return $collection;
	}
}
