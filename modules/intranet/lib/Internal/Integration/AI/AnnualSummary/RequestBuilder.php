<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\AI\AnnualSummary;

use Bitrix\Intranet\Internal\Entity\AnnualSummary\GenerationJobCollection;
use Bitrix\Intranet\Internal\Entity\AnnualSummary\MetricThreshold;
use Bitrix\Intranet\Internal\Entity\AnnualSummary\SummaryCollection;
use Bitrix\Intranet\Internal\Service\AnnualSummary\MetricCatalog;
use Bitrix\Intranet\Internal\Service\AnnualSummary\MetricLevelResolver;
use Bitrix\Intranet\Internal\Service\AnnualSummary\RegionThresholds;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Web\Json;

final class RequestBuilder
{
	private const MAX_TOTAL = 9007199254740991;
	private const MONTHLY_METRICS = [
		3 => ['ai.chat_requests_peak_month', 'ai.chat_requests_peak_month_total'],
		5 => ['tasks.most_productive_month', 'tasks.most_productive_month_completed_tasks'],
		7 => ['im.most_active_month', 'im.most_active_month_messages'],
		8 => ['crm.closed_deals.best_month', 'crm.closed_deals.best_month_total'],
	];
	private const MONTHS = [
		'январь', 'февраль', 'март', 'апрель', 'май', 'июнь',
		'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь',
	];

	public function buildCards(
		GenerationJobCollection $jobs,
		SummaryCollection $summaries,
		RegionThresholds $thresholds,
	): RequestInterface
	{
		$byUser = [];
		foreach ($summaries as $summary)
		{
			$byUser[$summary->getUserId()][$summary->getId()] = $summary;
		}
		$catalog = new MetricCatalog();
		$cards = [];
		foreach ($jobs as $job)
		{
			$code = $job->getCardType();
			$userSummaries = $byUser[$job->getUserId()] ?? [];
			$summary = $userSummaries[$code] ?? null;
			$metric = $catalog->getOrder($code);
			$threshold = $thresholds->getThreshold($code);
			if ($summary === null || $metric === null || $threshold === null)
			{
				throw new ArgumentException('Annual summary metric for the generation job is unavailable.');
			}
			$rawTotal = $summary->getTotal();
			if ($rawTotal > self::MAX_TOTAL)
			{
				throw new ArgumentException('Annual summary metric exceeds the supported total.');
			}
			$total = $metric === 1 ? intdiv($rawTotal, 60) : $rawTotal;
			$caption = 'ordinary';
			if (isset(self::MONTHLY_METRICS[$metric]))
			{
				[$monthCode, $countCode] = self::MONTHLY_METRICS[$metric];
				$month = ($userSummaries[$monthCode] ?? null)?->getTotal();
				$count = ($userSummaries[$countCode] ?? null)?->getTotal();
				if ($month !== null && $month >= 1 && $month <= 12
					&& $count !== null && $count >= 0 && $count <= $total)
				{
					$caption = ['month' => self::MONTHS[$month - 1], 'count' => $count];
				}
			}
			$cards[] = [
				'id' => (string)$job->getId(),
				'metric' => $metric,
				'total' => $total,
				'caption' => $caption,
				'level' => $this->getLevel($rawTotal, $threshold),
			];
		}
		$this->validateBatch($cards, ['id', 'metric', 'total', 'caption', 'level']);
		if (count($cards) > 18)
		{
			throw new ArgumentException('Annual summary cards batch exceeds 18 items.');
		}
		$schema = $this->schema('annual_summary_cards', [
			'id' => ['type' => 'string'],
			'title' => ['type' => 'string', 'minLength' => 35, 'maxLength' => 55],
			'statistic' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 30],
			'caption' => ['type' => 'string', 'minLength' => 40, 'maxLength' => 70],
		]);
		$schema['schema']['minItems'] = count($cards);
		$schema['schema']['maxItems'] = count($cards);

		return new Request(
			$cards,
			$this->prompt('cards-system'),
			str_replace('{{cards}}', Json::encode($cards), $this->prompt('cards-user')),
			['model' => 'bitrixgpt-5.5', 'temperature' => 0.4, 'top_p' => 0.9, 'max_tokens' => 4096],
			$schema,
			false,
		);
	}

	public function buildPersonal(
		GenerationJobCollection $jobs,
		SummaryCollection $summaries,
		RegionThresholds $thresholds,
	): RequestInterface
	{
		if (count($jobs) !== 2 || count($summaries) < 1 || count($summaries) > 5)
		{
			throw new ArgumentException('Annual summary personal request requires two jobs and one to five winners.');
		}
		$userId = null;
		$types = [];
		$items = [];
		foreach ($jobs as $job)
		{
			$type = $job->getCardType();
			$userId ??= $job->getUserId();
			if ($userId < 1 || $job->getUserId() !== $userId
				|| !in_array($type, ['intro', 'avatar'], true) || isset($types[$type]))
			{
				throw new ArgumentException('Annual summary personal jobs must identify one user and both card types.');
			}
			$types[$type] = true;
			$items[] = ['id' => (string)$job->getId(), 'cardType' => $type];
		}
		$this->validateBatch($items, ['id', 'cardType']);
		$catalog = new MetricCatalog();
		$winners = [];
		$codes = [];
		foreach ($summaries as $summary)
		{
			$code = $summary->getId();
			$metric = $catalog->getOrder($code);
			$threshold = $thresholds->getThreshold($code);
			$total = $summary->getTotal();
			if ($summary->getUserId() !== $userId || isset($codes[$code])
				|| $metric === null || $threshold === null || $total > self::MAX_TOTAL)
			{
				throw new ArgumentException('Annual summary personal winners must belong to the job user.');
			}
			$codes[$code] = true;
			$winners[] = [
				'code' => $code,
				'metric' => $metric,
				'total' => $metric === 1 ? intdiv($total, 60) : $total,
				'level' => $this->getLevel($total, $threshold),
			];
		}
		$variants = [];
		$input = [];
		foreach ($items as $index => $item)
		{
			$items[$index]['winners'] = $winners;
			$properties = ['id' => ['type' => 'string', 'const' => $item['id']]];
			if ($item['cardType'] === 'avatar')
			{
				$properties['title'] = ['type' => 'string', 'minLength' => 1, 'maxLength' => 80];
			}
			$properties['description'] = ['type' => 'string', 'minLength' => 1, 'maxLength' => 400];
			$variants[] = [
				'type' => 'object',
				'properties' => $properties,
				'required' => array_keys($properties),
				'additionalProperties' => false,
			];
			$input[$item['cardType'] . 'Id'] = $item['id'];
		}
		$input['toolsCount'] = count($winners);
		$input['winners'] = $winners;

		return new Request(
			$items,
			$this->prompt('personal-system'),
			str_replace('{{items}}', Json::encode($input), $this->prompt('personal-user')),
			['model' => 'bitrixgpt-5.5', 'temperature' => 0.4, 'top_p' => 0.9, 'max_tokens' => 4096],
			[
				'name' => 'annual_summary_personal',
				'strict' => true,
				'schema' => [
					'type' => 'array',
					'minItems' => 2,
					'maxItems' => 2,
					'items' => ['oneOf' => $variants],
				],
			],
			false,
		);
	}

	public function buildPredictions(array $items): RequestInterface
	{
		$this->validateBatch($items, ['id', 'theme']);
		foreach ($items as $item)
		{
			if (!is_string($item['theme']) || trim($item['theme']) === '')
			{
				throw new ArgumentException('Annual summary prediction theme must not be empty.');
			}
		}

		return new Request(
			$items,
			$this->prompt('predictions-system'),
			str_replace('{{items}}', Json::encode($items), $this->prompt('predictions-user')),
			['model' => 'bitrixgpt-5.5', 'temperature' => 0.8, 'top_p' => 0.95, 'max_tokens' => 4096],
			$this->schema('annual_summary_predictions', [
				'id' => ['type' => 'string'],
				'prediction' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 120],
			]),
			true,
		);
	}

	private function getLevel(int $total, MetricThreshold $threshold): string
	{
		return (new MetricLevelResolver())->resolve($total, $threshold);
	}

	private function validateBatch(array $items, array $fields): void
	{
		if (!array_is_list($items))
		{
			throw new ArgumentException('Annual summary AI input must be a list.');
		}
		$ids = [];
		foreach ($items as $item)
		{
			if (!is_array($item) || count($item) !== count($fields)
				|| array_diff($fields, array_keys($item)) !== []
				|| !is_string($item['id']) || preg_match('/^[1-9][0-9]{0,9}$/D', $item['id']) !== 1
				|| (int)$item['id'] > 2147483647 || isset($ids[$item['id']]))
			{
				throw new ArgumentException('Annual summary AI items must identify distinct generation jobs.');
			}
			$ids[$item['id']] = true;
		}
	}

	private function schema(string $name, array $properties): array
	{
		return [
			'name' => $name,
			'strict' => true,
			'schema' => [
				'type' => 'array',
				'items' => [
					'type' => 'object',
					'properties' => $properties,
					'required' => array_keys($properties),
					'additionalProperties' => false,
				],
			],
		];
	}

	private function prompt(string $name): string
	{
		return file_get_contents(__DIR__ . '/prompts/' . $name . '.txt');
	}
}
