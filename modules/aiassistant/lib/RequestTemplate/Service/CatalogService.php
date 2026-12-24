<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Service;

use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\RequestTemplate\Dto\TemplateDto;
use Bitrix\AiAssistant\RequestTemplate\Enum\ErrorCode;
use Bitrix\AiAssistant\RequestTemplate\Repository\FavoriteRepository;
use Bitrix\AiAssistant\RequestTemplate\Repository\TemplateRepository;
use Bitrix\Main\Result;

/**
 * The reading side of the catalog: the whole window in one call, the search, and one record with
 * its full text.
 *
 * Nothing here decides who sees what - that is
 * {@see \Bitrix\AiAssistant\RequestTemplate\Access\VisibilityScope} inside the repositories - and
 * nothing here builds the shape of an answer, that is {@see CatalogPresenter}. What is left is the
 * order of the calls and the one refusal the reading side has: a record that is not visible does
 * not exist.
 */
final class CatalogService
{
	/**
	 * The surfaces of the messenger. The list is held against the incoming value for the journal
	 * alone: filtering by surface is off at stage 1 (BRIEF), and an unknown surface is never a
	 * reason to refuse a person their catalog.
	 */
	public const KNOWN_SOURCES = ['chat_main', 'chat_sidebar', 'chat_mobile'];

	/** The source comes from the client as is, so the journal gets a bounded single line of it. */
	public const LOGGED_SOURCE_LENGTH = 64;

	private readonly SectionBuilder $sectionBuilder;
	private readonly TemplateRepository $templateRepository;
	private readonly FavoriteRepository $favoriteRepository;
	private readonly LanguageResolver $languageResolver;
	private readonly CatalogPresenter $presenter;
	private readonly TracedLogger $logger;

	public function __construct(
		TracedLogger $logger,
		?SectionBuilder $sectionBuilder = null,
		?TemplateRepository $templateRepository = null,
		?FavoriteRepository $favoriteRepository = null,
		?LanguageResolver $languageResolver = null,
		?CatalogPresenter $presenter = null,
	)
	{
		$this->sectionBuilder = $sectionBuilder ?? new SectionBuilder();
		$this->templateRepository = $templateRepository ?? new TemplateRepository();
		$this->favoriteRepository = $favoriteRepository ?? new FavoriteRepository();
		$this->languageResolver = $languageResolver ?? new LanguageResolver();
		$this->presenter = $presenter ?? new CatalogPresenter();
		$this->logger = $logger;
	}

	/** Data: `sections`, `clusters` and `items` - everything the catalog window opens with. */
	public function picker(int $userId, ?string $source = null): Result
	{
		$this->noteSource('picker', $source);

		$catalog = $this->sectionBuilder->build($userId, $this->languageResolver->resolve());

		$items = [];
		foreach ($catalog['templates'] as $template)
		{
			$items[$template->key] = $this->presenter->item(
				$template,
				isset($catalog['favorites'][$template->key]),
			);
		}

		return (new Result())->setData([
			'sections' => $catalog['sections'],
			'clusters' => $catalog['clusters'],
			'items' => $this->presenter->items($items),
		]);
	}

	/** Data: `items` and `order` - the map of what was found and the order to show it in. */
	public function search(int $userId, string $query, ?string $source = null): Result
	{
		$this->noteSource('search', $source);

		$languages = $this->languageResolver->resolve();
		$found = $this->templateRepository->searchVisible($userId, $languages, $query);
		$favorites = $this->favoriteKeys($userId);

		$items = [];
		$order = [];
		foreach ($found as $template)
		{
			$items[$template->key] = $this->presenter->item($template, isset($favorites[$template->key]));
			$order[] = $template->key;
		}

		return (new Result())->setData([
			'items' => $this->presenter->items($items),
			'order' => $order,
		]);
	}

	/** Data: the record with its whole instruction. */
	public function get(int $userId, string $id): Result
	{
		$result = new Result();

		$template = $this->templateRepository->findByKey($userId, $id, $this->languageResolver->resolve());
		if (!$template instanceof TemplateDto)
		{
			return $result->addError(ErrorCode::ItemNotFound->toError());
		}

		$favorites = $this->favoriteKeys($userId);

		return $result->setData($this->presenter->full($template, isset($favorites[$template->key])));
	}

	/** @return array<string, bool> */
	private function favoriteKeys(int $userId): array
	{
		return array_fill_keys($this->favoriteRepository->getKeys($userId), true);
	}

	private function noteSource(string $action, ?string $source): void
	{
		if ($source === null || $source === '' || in_array($source, self::KNOWN_SOURCES, true))
		{
			return;
		}

		$this->logger->notice(
			'RequestTemplate catalog: unknown source {source} in {action}',
			['source' => $this->loggableSource($source), 'action' => $action],
		);
	}

	private function loggableSource(string $source): string
	{
		$singleLine = preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', mb_scrub($source, 'UTF-8')) ?? '';

		return mb_substr($singleLine, 0, self::LOGGED_SOURCE_LENGTH);
	}
}
