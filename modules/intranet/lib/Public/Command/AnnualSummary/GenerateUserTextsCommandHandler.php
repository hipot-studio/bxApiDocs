<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\AnnualSummary;

use Bitrix\Intranet\Internal\Entity\AnnualSummary\GenerationJob;
use Bitrix\Intranet\Internal\Entity\AnnualSummary\GenerationJobCollection;
use Bitrix\Intranet\Internal\Entity\AnnualSummary\SummaryCollection;
use Bitrix\Intranet\Internal\Integration\AI\AnnualSummary\Client;
use Bitrix\Intranet\Internal\Integration\AI\AnnualSummary\RequestBuilder;
use Bitrix\Intranet\Internal\Repository\AnnualSummaryGenerationJobRepository;
use Bitrix\Intranet\Internal\Service\AnnualSummary\RegionThresholds;

final class GenerateUserTextsCommandHandler
{
	private const PREDICTION_THEMES = [
		'созвон', 'планёрка', 'дедлайн', 'утро понедельника', 'вечер пятницы', 'рабочий чат',
		'новый коллега', 'общий проект', 'запуск проекта', 'мозговой штурм', 'сложная задача',
		'задача, закрытая до обеда', 'благодарность коллеге', 'помощь в последний момент',
		'обратная связь', 'договорённость', 'отпуск', 'возвращение из отпуска', 'кофе с коллегами',
		'идея на ходу', 'план на квартал', 'согласование', 'переговоры с клиентом', 'командный праздник',
		'внутренняя шутка команды', 'первая задача утром', 'длинный рабочий день', 'маленькая победа',
		'итоги месяца', 'неожиданное решение',
	];

	public function __construct(private readonly Client $client = new Client())
	{
	}

	public function createJobs(int $userId, SummaryCollection $top): GenerationJobCollection
	{
		$repository = new AnnualSummaryGenerationJobRepository();
		$jobs = new GenerationJobCollection();
		foreach ($top as $summary)
		{
			$jobs->add($repository->create($userId, $summary->getId()));
		}
		foreach ($top->empty() ? ['prediction'] : ['intro', 'avatar', 'prediction'] as $cardType)
		{
			$jobs->add($repository->create($userId, $cardType));
		}

		return $jobs;
	}

	public function sendRequests(
		GenerationJobCollection $jobs,
		SummaryCollection $summaries,
		SummaryCollection $top,
		RegionThresholds $thresholds,
	): GenerationJobCollection
	{
		$cards = new GenerationJobCollection();
		$personal = new GenerationJobCollection();
		$predictions = new GenerationJobCollection();
		foreach ($jobs as $job)
		{
			match ($job->getCardType())
			{
				'intro', 'avatar' => $personal->add($job),
				'prediction' => $predictions->add($job),
				default => $cards->add($job),
			};
		}
		$builder = new RequestBuilder();
		$failed = new GenerationJobCollection();
		foreach ([$cards, $personal, $predictions] as $index => $batch)
		{
			if ($batch->isEmpty())
			{
				continue;
			}

			try
			{
				$request = match ($index)
				{
					0 => $builder->buildCards($batch, $summaries, $thresholds),
					1 => $builder->buildPersonal($batch, $top, $thresholds),
					2 => $builder->buildPredictions($batch->map(fn (GenerationJob $job): array => [
						'id' => (string)$job->getId(),
						'theme' => self::PREDICTION_THEMES[
							hexdec(substr(hash('sha256', '2027:' . $job->getUserId()), 0, 8)) % 30
						],
					])),
				};
				if ($this->client->send($request)->isSuccess())
				{
					continue;
				}
			}
			catch (\Throwable)
			{
			}
			foreach ($batch as $job)
			{
				$failed->add($job);
			}
		}

		return $failed;
	}

	public function failJobs(GenerationJobCollection $jobs): void
	{
		(new FailGenerationJobsCommandHandler())(new FailGenerationJobsCommand($jobs));
	}
}
