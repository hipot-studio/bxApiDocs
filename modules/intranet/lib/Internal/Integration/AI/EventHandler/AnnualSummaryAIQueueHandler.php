<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\AI\EventHandler;

use Bitrix\AI\Engine\IEngine;
use Bitrix\AI\Result;
use Bitrix\Intranet\Internal\Entity\AnnualSummary\Card;
use Bitrix\Intranet\Internal\Entity\AnnualSummary\CardCollection;
use Bitrix\Intranet\Internal\Entity\AnnualSummary\GenerationJob;
use Bitrix\Intranet\Internal\Entity\AnnualSummary\GenerationJobCollection;
use Bitrix\Intranet\Internal\Integration\AI\AnnualSummary\Payload;
use Bitrix\Intranet\Internal\Repository\AnnualSummaryGenerationJobRepository;
use Bitrix\Intranet\Public\Command\AnnualSummary\FailGenerationJobsCommand;
use Bitrix\Intranet\Public\Command\AnnualSummary\SaveGeneratedCardsCommand;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\SystemException;

final class AnnualSummaryAIQueueHandler
{
	public static function onQueueJobExecute(Event $event): void
	{
		$ids = self::getJobIds($event);
		if ($ids === null)
		{
			return;
		}
		try
		{
			$jobs = (new AnnualSummaryGenerationJobRepository())->getByIds($ids);
			if (count($jobs) !== count($ids))
			{
				return;
			}
			$byId = [];
			foreach ($jobs as $job)
			{
				$byId[(string)$job->getId()] = $job;
			}
			$response = $event->getParameter('result');
			$data = $response instanceof Result ? $response->getJsonData() : null;
			if (!is_array($data) || !array_is_list($data) || count($data) !== count($jobs))
			{
				self::failJobs($jobs, 'INVALID_AI_RESPONSE');

				return;
			}
			$payload = $event->getParameter('engine')->getPayload();
			$prediction = $payload instanceof Payload && $payload->getRequest()->isPrediction();
			$types = $jobs->map(static fn (GenerationJob $job): string => $job->getCardType());
			$userIds = $jobs->map(static fn (GenerationJob $job): int => $job->getUserId());
			$personal = array_intersect(['intro', 'avatar'], $types) !== [];
			if ($personal && ($prediction || count($jobs) !== 2
				|| count(array_unique($userIds)) !== 1 || array_diff(['intro', 'avatar'], $types) !== []))
			{
				self::failJobs($jobs, 'INVALID_AI_RESPONSE');

				return;
			}
			$items = $payload instanceof Payload ? array_column($payload->getRequest()->getItems(), null, 'id') : [];
			$themes = $prediction ? array_column($payload->getRequest()->getItems(), 'theme', 'id') : [];
			$cards = new CardCollection();
			$fields = $prediction ? ['prediction'] : ['title', 'statistic', 'caption', 'description', 'theme'];
			$seen = [];
			foreach ($data as $texts)
			{
				$id = is_array($texts) ? ($texts['id'] ?? null) : null;
				if (!is_string($id) || !isset($byId[$id]) || isset($seen[$id])
					|| array_diff(array_keys($texts), ['id', ...$fields]) !== [])
				{
					self::failJobs($jobs, 'INVALID_AI_RESPONSE');

					return;
				}
				$job = $byId[$id];
				if ($personal && !self::isValidPersonalText($texts, $job->getCardType()))
				{
					self::failJobs($jobs, 'INVALID_AI_RESPONSE');

					return;
				}
				if (!$prediction && !$personal
					&& (!isset($items[$id]) || !self::isValidMetricText($texts, $items[$id])))
				{
					self::failJobs($jobs, 'INVALID_AI_RESPONSE');

					return;
				}
				$seen[$id] = true;
				$valid = true;
				$hasText = false;
				foreach ($fields as $field)
				{
					$text = $texts[$field] ?? null;
					$valid = $valid && ($text === null || is_string($text));
					$hasText = $hasText || (is_string($text) && trim($text) !== '');
				}
				if (!$valid || !$hasText)
				{
					self::failJobs($jobs, 'INVALID_AI_RESPONSE');

					return;
				}
				$card = new Card($job->getUserId(), $job->getCardType());
				if ($prediction)
				{
					if (!isset($themes[$id]) || mb_strlen($texts['prediction']) > 120)
					{
						self::failJobs($jobs, 'INVALID_AI_RESPONSE');

						return;
					}
					$card->setDescription($texts['prediction'])->setTheme($themes[$id]);
				}
				else
				{
					$card->setTitle($texts['title'] ?? null)->setStatistic($texts['statistic'] ?? null)
						->setDescription($personal ? $texts['description'] : ($texts['caption'] ?? null))
						->setTheme($texts['theme'] ?? null)
					;
				}
				$cards->add($card);
			}
			$result = (new SaveGeneratedCardsCommand($cards, $jobs))->run();
			if (!$result->isSuccess())
			{
				throw new SystemException('GENERATION_SAVE_FAILED', 24001);
			}
		}
		catch (\Throwable)
		{
			throw new SystemException('GENERATION_SAVE_FAILED', 24001);
		}
	}

	public static function onQueueJobFail(Event $event): void
	{
		$ids = self::getJobIds($event);
		if ($ids === null)
		{
			return;
		}
		try
		{
			$jobs = (new AnnualSummaryGenerationJobRepository())->getByIds($ids);
			if (count($jobs) === count($ids))
			{
				$error = $event->getParameter('error');
				self::failJobs($jobs, 'AI_GENERATION_FAILED', $error instanceof Error ? $error : null);
			}
		}
		catch (\Throwable)
		{
			throw new SystemException('GENERATION_SAVE_FAILED', 24001);
		}
	}

	/** @return list<int>|null */
	private static function getJobIds(Event $event): ?array
	{
		$engine = $event->getParameter('engine');
		if (!$engine instanceof IEngine)
		{
			return null;
		}
		$context = $engine->getContext();
		$parameters = $context->getParameters();
		if ($context->getModuleId() !== 'intranet' || $context->getContextId() !== 'annual_summary_texts'
			|| $context->getUserId() !== 0 || !is_array($parameters) || count($parameters) !== 1
			|| !is_array($parameters['jobIds'] ?? null) || !array_is_list($parameters['jobIds'])
			|| $parameters['jobIds'] === [])
		{
			return null;
		}
		$ids = [];
		foreach ($parameters['jobIds'] as $id)
		{
			if (!is_int($id) || $id < 1 || $id > 2147483647 || isset($ids[$id]))
			{
				return null;
			}
			$ids[$id] = true;
		}

		return $parameters['jobIds'];
	}

	private static function isValidMetricText(array $texts, array $input): bool
	{
		$limits = ['title' => [35, 55], 'statistic' => [1, 30], 'caption' => [40, 70]];
		if (count($texts) !== 4 || array_diff(array_keys($texts), ['id', ...array_keys($limits)]) !== [])
		{
			return false;
		}
		$garbage = '/placeholder|reasoning|```|[\x22\x27](?:id|title|statistic|caption)[\x22\x27]\s*:/iu';
		foreach ($limits as $field => [$minimum, $maximum])
		{
			$text = $texts[$field] ?? null;
			if (!is_string($text) || preg_match('/\S/u', $text) !== 1
				|| mb_strlen($text) < $minimum || mb_strlen($text) > $maximum || strip_tags($text) !== $text
				|| preg_match($garbage, $text) === 1)
			{
				return false;
			}
		}
		$metric = $input['metric'] ?? null;
		if (self::getMetricNumbers($texts['title'], $metric) !== []
			|| self::getMetricNumbers($texts['statistic'], $metric) !== [(string)($input['total'] ?? '')])
		{
			return false;
		}
		$months = [
			'январь' => 'январ(?:ь|я|е|ю|ём|ем)', 'февраль' => 'феврал(?:ь|я|е|ю|ём|ем)',
			'март' => 'март(?:а|е|у|ом)?', 'апрель' => 'апрел(?:ь|я|е|ю|ем)',
			'май' => 'ма(?:й|я|е|ю|ем)', 'июнь' => 'июн(?:ь|я|е|ю|ем)',
			'июль' => 'июл(?:ь|я|е|ю|ем)', 'август' => 'август(?:а|е|у|ом)?',
			'сентябрь' => 'сентябр(?:ь|я|е|ю|ём|ем)', 'октябрь' => 'октябр(?:ь|я|е|ю|ём|ем)',
			'ноябрь' => 'ноябр(?:ь|я|е|ю|ём|ем)', 'декабрь' => 'декабр(?:ь|я|е|ю|ём|ем)',
		];
		$found = [];
		foreach ($months as $month => $pattern)
		{
			if (preg_match('/(?<!\p{L})' . $pattern . '(?!\p{L})/iu', $texts['caption']) === 1)
			{
				$found[] = $month;
			}
		}
		$caption = $input['caption'] ?? null;
		$numbers = self::getMetricNumbers($texts['caption'], $metric);
		if ($caption === 'ordinary')
		{
			return $found === [] && $numbers === [];
		}

		return is_array($caption) && $found === [($caption['month'] ?? null)]
			&& $numbers === [(string)($caption['count'] ?? '')];
	}

	private static function getMetricNumbers(string $text, ?int $metric): array
	{
		if ($metric === 3)
		{
			$text = preg_replace('/(?<!\p{L})(?:B(?:itrix)?GPT|БитриксGPT)\s*5[.,]5(?![\p{L}\d])/iu', '', $text);
		}
		preg_match_all(
			'/[+\-\x{2212}]?[0-9]+(?:[ \x{00A0}\x{202F}][0-9]{3})*(?:[.,][0-9]+)*/u',
			$text,
			$matches,
		);
		$numbers = array_map(static function (string $number): string {
			$digits = preg_replace('/[ \x{00A0}\x{202F}]/u', '', $number);

			return ltrim($digits, '0') ?: '0';
		}, $matches[0]);

		return $numbers;
	}

	private static function isValidPersonalText(array $texts, string $type): bool
	{
		$limits = $type === 'avatar' ? ['title' => 80, 'description' => 400] : ['description' => 400];
		if (count($texts) !== count($limits) + 1 || array_diff(array_keys($texts), ['id', ...array_keys($limits)]) !== [])
		{
			return false;
		}
		foreach ($limits as $field => $maximum)
		{
			$text = $texts[$field] ?? null;
			if (!is_string($text) || preg_match('/\S/u', $text) !== 1
				|| mb_strlen($text) > $maximum || strip_tags($text) !== $text)
			{
				return false;
			}
		}

		return true;
	}

	private static function failJobs(GenerationJobCollection $jobs, string $reason, ?Error $error = null): void
	{
		try
		{
			$context = ['jobIds' => $jobs->map(static fn (GenerationJob $job): int => $job->getId())];
			$code = $error?->getCode();
			if (is_int($code) || (is_string($code) && preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D', $code) === 1))
			{
				$context['errorCode'] = $code;
			}
			(new LoggerFactory())->createById('intranet.annual_summary.ai', isCheckEnabledFromRegistry: false)
				?->warning($reason, $context)
			;
		}
		catch (\Throwable)
		{
		}
		$result = (new FailGenerationJobsCommand($jobs))->run();
		if (!$result->isSuccess())
		{
			throw new SystemException('GENERATION_SAVE_FAILED', 24001);
		}
	}
}
