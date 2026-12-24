<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Widget\Repository;

use Bitrix\AiAssistant\Core\Dto\HintButton;
use Bitrix\AiAssistant\Core\Dto\HintDto;
use Bitrix\AiAssistant\Widget\Model\HintWidgetTable;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\ORM\Data\AddResult;
use Bitrix\Main\Data\Cache;

class HintWidgetRepository
{
	private const CACHE_TTL = 10800;
	private const CACHE_DIR = '/aiassistant/hint_widget';

	private readonly Cache $cache;

	public function __construct(
		?Cache $cache = null,
	)
	{
		$this->cache = $cache ?? Cache::createInstance();
	}

	public function add(HintDto $hintDto, int $expiresIn): AddResult
	{
		$result = HintWidgetTable::add(
			$this->getDataForAdd($hintDto, $expiresIn),
		);
		$this->invalidateCache($hintDto->userId);

		return $result;
	}

	public function clear(int $userId, DateTime $expiresAt, int $triggerProgressId): void
	{
		$condition = [
			'USER_ID' => $userId,
			'<EXPIRES_AT' => $expiresAt,
		];

		if (!empty($triggerProgressId))
		{
			$condition = [
				'LOGIC' => 'OR',
				$condition,
				[
					'USER_ID' => $userId,
					'TRIGGER_PROGRESS_ID' => $triggerProgressId,
				],
			];
		}

		HintWidgetTable::deleteByFilter($condition);
		$this->invalidateCache($userId);
	}

	public function clearExpiredBefore(DateTime $expiresAt): void
	{
		$userIds = HintWidgetTable::query()
			->setSelect(['USER_ID'])
			->where('EXPIRES_AT', '<', $expiresAt)
			->setDistinct()
			->fetchAll()
		;

		if (empty($userIds))
		{
			return;
		}

		HintWidgetTable::deleteByFilter([
			'<EXPIRES_AT' => $expiresAt,
		]);

		foreach ($userIds as $row)
		{
			$userId = (int)($row['USER_ID'] ?? 0);
			if ($userId > 0)
			{
				$this->invalidateCache($userId);
			}
		}
	}

	public function get(int $userId, DateTime $expiresAt): ?HintDto
	{
		[$hit, $row] = $this->readFromCache($userId);
		if (!$hit)
		{
			$row = $this->fetchLatestRow($userId);
			$this->writeToCache($userId, $row);
		}
		if ($row === null)
		{
			return null;
		}
		if ($this->expired($row, $expiresAt))
		{
			$this->writeToCache($userId, null);

			return null;
		}

		return $this->makeDto($row, $userId);
	}

	/**
	 * @return list{bool, ?array} [hit, row]
	 */
	private function readFromCache(int $userId): array
	{
		if ($this->cache->initCache(self::CACHE_TTL, $this->getWidgetCacheKey($userId), self::CACHE_DIR))
		{
			$data = $this->cache->getVars();

			return [true, $data['row'] ?? null];
		}

		return [false, null];
	}

	private function writeToCache(int $userId, ?array $row): void
	{
		$cacheId = $this->getWidgetCacheKey($userId);

		if ($this->cache->startDataCache(self::CACHE_TTL, $cacheId, self::CACHE_DIR))
		{
			$this->cache->endDataCache(['row' => $row]);
		}
	}

	private function fetchLatestRow(int $userId): ?array
	{
		$row = HintWidgetTable::query()
			->setSelect([
				'USER_ID',
				'HINT_ID',
				'TITLE',
				'CONTENT',
				'MESSAGE',
				'SKIP_NOTIFY_MESSAGE',
				'TRIGGER_PROGRESS_ID',
				'SCENARIO_ID',
				'CONTEXT',
				'BUTTONS',
				'TTL',
				'CREATED_AT',
				'EXPIRES_AT',
			])
			->where('USER_ID', '=', $userId)
			->setOrder(['CREATED_AT' => 'DESC'])
			->setLimit(1)
			->fetch()
		;

		return $row ?: null;
	}

	private function expired(array $row, DateTime $expiresAt): bool
	{
		$rowTs = $row['EXPIRES_AT'] instanceof DateTime ? $row['EXPIRES_AT']->getTimestamp() : 0;

		return $rowTs < $expiresAt->getTimestamp();
	}

	private function makeDto(array $row, int $userId): HintDto
	{
		$buttons = array_map(
			static fn(array $buttonData) => HintButton::createFromArray($buttonData),
			$row['BUTTONS'] ?? [],
		);

		return new HintDto(
			userId: $userId,
			hintId: $row['HINT_ID'],
			title: $row['TITLE'],
			content: $row['CONTENT'],
			message: $row['MESSAGE'],
			skipNotifyMessage: (bool)$row['SKIP_NOTIFY_MESSAGE'],
			triggerProgressId: $row['TRIGGER_PROGRESS_ID'],
			scenarioId: $row['SCENARIO_ID'],
			context: json_decode($row['CONTEXT'] ?? '', true),
			ttl: (int)$row['TTL'],
			buttons: $buttons,
		);
	}

	private function getWidgetCacheKey(int $userId): string
	{
		return 'hint_widget_' . $userId;
	}

	private function invalidateCache(?int $userId = null): void
	{
		if ($userId !== null)
		{
			$this->cache->clean($this->getWidgetCacheKey($userId), self::CACHE_DIR);
		}
		else
		{
			$this->cache->cleanDir(self::CACHE_DIR);
		}
	}

	protected function getDataForAdd(HintDto $hintDto, int $expiresIn): array
	{
		return [
			'USER_ID' => $hintDto->userId,
			'HINT_ID' => $hintDto->hintId,
			'TITLE' => $hintDto->title,
			'CONTENT' => $hintDto->content,
			'MESSAGE' => $hintDto->message,
			'SKIP_NOTIFY_MESSAGE' => $hintDto->skipNotifyMessage,
			'TRIGGER_PROGRESS_ID' => $hintDto->triggerProgressId,
			'SCENARIO_ID' => $hintDto->scenarioId,
			'CONTEXT' => json_encode($hintDto->context, JSON_UNESCAPED_UNICODE),
			'TTL' => $hintDto->ttl,
			'CREATED_AT' => new DateTime(),
			'EXPIRES_AT' => (new DateTime())->add($expiresIn . ' seconds'),
			'BUTTONS' => array_map(
				static fn(HintButton $button) => $button->toArray(),
				$hintDto->buttons,
			),
		];
	}
}
