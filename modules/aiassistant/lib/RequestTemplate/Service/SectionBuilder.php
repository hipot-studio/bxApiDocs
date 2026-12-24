<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Service;

use Bitrix\AiAssistant\RequestTemplate\Dto\TemplateDto;
use Bitrix\AiAssistant\RequestTemplate\Enum\TemplateType;
use Bitrix\AiAssistant\RequestTemplate\Repository\FavoriteRepository;
use Bitrix\AiAssistant\RequestTemplate\Repository\TemplateRepository;
use Bitrix\AiAssistant\RequestTemplate\Repository\UsageRepository;

/**
 * The layout of the catalog window: the five sections and the clusters of the system set.
 *
 * The visible records are read once and everything is laid out over that one list, so a record can
 * never appear in a section while being missing from the map of records the sections point into.
 * A cluster is built out of what is visible, which is why an empty one simply never appears
 * (PRD D-018).
 */
final class SectionBuilder
{
	public const RECENT_LIMIT = 3;
	public const FREQUENT_LIMIT = 5;

	/** Below this many runs inside the window a record is used, not used often. */
	public const FREQUENT_MIN_RUNS = 2;

	private const SECTION_RECENT = 'recent';
	private const SECTION_FREQUENT = 'frequent';
	private const SECTION_FAVORITE = 'favorite';
	private const SECTION_PERSONAL = 'personal';
	private const SECTION_RECOMMENDED = 'recommended';

	private readonly TemplateRepository $templateRepository;
	private readonly UsageRepository $usageRepository;
	private readonly FavoriteRepository $favoriteRepository;
	private readonly CatalogPresenter $presenter;

	public function __construct(
		?TemplateRepository $templateRepository = null,
		?UsageRepository $usageRepository = null,
		?FavoriteRepository $favoriteRepository = null,
		?CatalogPresenter $presenter = null,
	)
	{
		$this->templateRepository = $templateRepository ?? new TemplateRepository();
		$this->usageRepository = $usageRepository ?? new UsageRepository();
		$this->favoriteRepository = $favoriteRepository ?? new FavoriteRepository();
		$this->presenter = $presenter ?? new CatalogPresenter();
	}

	/**
	 * `templates` and `favorites` travel out along with the layout: the caller builds the map of
	 * records of the answer out of them without reading the catalog a second time.
	 *
	 * @param string[] $languages
	 * @return array{
	 *     sections: array<string, string[]>,
	 *     clusters: array<int, array<string, mixed>>,
	 *     templates: array<string, TemplateDto>,
	 *     favorites: array<string, bool>,
	 * }
	 */
	public function build(int $userId, array $languages): array
	{
		$templates = [];
		foreach ($this->templateRepository->findVisible($userId, $languages) as $template)
		{
			$templates[$template->key] = $template;
		}

		$favoriteKeys = $this->favoriteRepository->getKeys($userId);
		// A record with no text in the language of the reader is not shown, so it must not take one of
		// the few places of a section either (ADR 3.2): the limit is applied among the shown ones.
		$shownKeys = array_keys($templates);

		return [
			'sections' => [
				self::SECTION_RECENT => $this->visibleOnly(
					$this->usageRepository->findRecent($userId, self::RECENT_LIMIT, $shownKeys),
					$templates,
				),
				self::SECTION_FREQUENT => $this->visibleOnly(
					$this->usageRepository->findFrequent(
						$userId,
						self::FREQUENT_MIN_RUNS,
						UsageRepository::WINDOW_DAYS,
						self::FREQUENT_LIMIT,
						$shownKeys,
					),
					$templates,
				),
				// The order a person marked them in: their own order of a section of their own.
				self::SECTION_FAVORITE => $this->visibleOnly($favoriteKeys, $templates),
				self::SECTION_PERSONAL => $this->keysOf(
					$templates,
					static fn(TemplateDto $template): bool => $template->type === TemplateType::Personal,
				),
				self::SECTION_RECOMMENDED => $this->keysOf(
					$templates,
					static fn(TemplateDto $template): bool => $template->isRecommended
						&& $template->type === TemplateType::System,
				),
			],
			'clusters' => $this->buildClusters($templates, $languages),
			'templates' => $templates,
			'favorites' => array_fill_keys($favoriteKeys, true),
		];
	}

	/**
	 * @param array<string, TemplateDto> $templates
	 * @param string[] $languages
	 * @return array<int, array<string, mixed>>
	 */
	private function buildClusters(array $templates, array $languages): array
	{
		$keysByCluster = [];
		foreach ($templates as $template)
		{
			if ($template->clusterCode !== null && $template->clusterCode !== '')
			{
				$keysByCluster[$template->clusterCode][] = $template->key;
			}
		}

		if ($keysByCluster === [])
		{
			return [];
		}

		$clusters = [];
		// The repository hands the clusters back in the order of the set, and a code the set does
		// not name is not among them: a heading of its own is what makes a cluster showable.
		$codes = array_map(static fn($code): string => (string)$code, array_keys($keysByCluster));
		foreach ($this->templateRepository->findClusters($codes, $languages) as $code => $cluster)
		{
			$clusters[] = $this->presenter->cluster(
				$cluster['code'],
				$cluster['title'],
				$cluster['sort'],
				$keysByCluster[$code] ?? [],
			);
		}

		return $clusters;
	}

	/**
	 * @param string[] $keys
	 * @param array<string, TemplateDto> $templates
	 * @return string[]
	 */
	private function visibleOnly(array $keys, array $templates): array
	{
		return array_values(array_filter(
			$keys,
			static fn(string $key): bool => isset($templates[$key]),
		));
	}

	/**
	 * @param array<string, TemplateDto> $templates
	 * @param callable(TemplateDto): bool $matches
	 * @return string[]
	 */
	private function keysOf(array $templates, callable $matches): array
	{
		$matched = array_filter($templates, $matches);

		return array_map(static fn(TemplateDto $template): string => $template->key, array_values($matched));
	}
}
