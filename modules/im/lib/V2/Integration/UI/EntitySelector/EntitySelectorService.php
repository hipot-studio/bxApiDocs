<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\UI\EntitySelector;

use Bitrix\Im\V2\Application\Features;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Result;
use Bitrix\Im\V2\Service\Context;
use Bitrix\Im\V2\Service\Locator;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Query\Filter\Helper;
use Bitrix\UI\EntitySelector\BaseProvider;
use Bitrix\UI\EntitySelector\Dialog;
use Bitrix\UI\EntitySelector\SearchQuery;

class EntitySelectorService
{
	private const DIALOG_ID = 'im-chat-search';

	private const DIALOG_CONTEXT = 'IM_CHAT_SEARCH';

	private const ALLOWLIST = 'Im.Search.EntitySelectorAllowlist';

	private ?SearchDialogFactory $searchDialogFactory = null;

	public function doSearch(int $userId, mixed $dialog, mixed $searchQuery): Result
	{
		return $this->withUser($userId, function () use ($userId, $dialog, $searchQuery): Result {
			if (!$this->uiReady())
			{
				return $this->failure(SearchError::SEARCH_UNAVAILABLE);
			}

			$input = new SearchInput();
			$entityResult = $input->readEntity($dialog);
			if (!$entityResult->isSuccess())
			{
				return $entityResult;
			}

			$queryResult = $input->readQuery($searchQuery);
			if (!$queryResult->isSuccess())
			{
				return $queryResult;
			}

			$resolved = $this->resolveEntry($entityResult->getResult(), $input);
			if ($resolved instanceof Result)
			{
				return $resolved;
			}

			$provider = $this->openOrFail($resolved['entry'], $resolved['options']);
			if ($provider instanceof Result)
			{
				return $provider;
			}

			$parsed = $queryResult->getResult();
			$words = $this->words(
				is_array($parsed) ? ($parsed['words'] ?? null) : null,
				is_array($parsed) && is_string($parsed['query'] ?? null) ? $parsed['query'] : '',
			);
			if ($words === [])
			{
				return $this->failure(SearchError::SEARCH_QUERY_TOO_SHORT);
			}

			// Access precedes the index threshold so a short query cannot mask a closed chat.
			$denied = $this->denyContext($userId, $resolved['options']);
			if ($denied instanceof Result)
			{
				return $denied;
			}

			if ($provider->isPreparedQuerySearchable(implode(' ', $words)) === false)
			{
				return $this->failure(SearchError::SEARCH_QUERY_TOO_SHORT);
			}

			$query = new SearchQuery(['queryWords' => $words]);
			if (!$provider->isAvailable())
			{
				return $this->success([
					'dialog' => $this->blankDialog()->getAjaxData(),
					'searchQuery' => $query->jsonSerialize(),
					'isComplete' => true,
				]);
			}

			$built = $this->createWithProvider(
				$resolved['entry'],
				$provider,
				$resolved['fillRecentItems'],
			);
			$built->doSearch($query);

			return $this->success([
				'dialog' => $built->getAjaxData(),
				'searchQuery' => $query->jsonSerialize(),
				'isComplete' => $provider->isComplete(),
			]);
		});
	}

	public function load(int $userId, mixed $dialog): Result
	{
		return $this->withUser($userId, function () use ($userId, $dialog): Result {
			if (!$this->uiReady())
			{
				return $this->failure(SearchError::SEARCH_UNAVAILABLE);
			}

			$input = new SearchInput();
			$entityResult = $input->readEntity($dialog);
			if (!$entityResult->isSuccess())
			{
				return $entityResult;
			}

			$resolved = $this->resolveEntry($entityResult->getResult(), $input);
			if ($resolved instanceof Result)
			{
				return $resolved;
			}

			$provider = $this->openOrFail($resolved['entry'], $resolved['options']);
			if ($provider instanceof Result)
			{
				return $provider;
			}

			$denied = $this->denyContext($userId, $resolved['options']);
			if ($denied instanceof Result)
			{
				return $denied;
			}

			if (!$provider->isAvailable())
			{
				return $this->success([
					'dialog' => $this->blankDialog()->getAjaxData(),
				]);
			}

			$built = $this->createWithProvider(
				$resolved['entry'],
				$provider,
				$resolved['fillRecentItems'],
			);
			$built->load();

			return $this->success([
				'dialog' => $built->getAjaxData(),
			]);
		});
	}

	public function saveRecentItems(int $userId, mixed $dialog, mixed $recentItems): Result
	{
		return $this->withUser($userId, function () use ($userId, $dialog, $recentItems): Result {
			if (!$this->uiReady())
			{
				return $this->failure(SearchError::SEARCH_UNAVAILABLE);
			}

			$input = new SearchInput();
			$entityResult = $input->readEntity($dialog);
			if (!$entityResult->isSuccess())
			{
				return $entityResult;
			}

			$itemsResult = $input->readRecentItems($recentItems);
			if (!$itemsResult->isSuccess())
			{
				return $itemsResult;
			}

			$resolved = $this->resolveEntry($entityResult->getResult(), $input);
			if ($resolved instanceof Result)
			{
				return $resolved;
			}

			$rawItems = $itemsResult->getResult();
			$prepared = $this->prepareOwnItems(
				is_array($rawItems) ? $rawItems : [],
				$resolved['entry'],
				$input,
			);
			if ($prepared instanceof Result)
			{
				return $prepared;
			}

			$provider = $this->openOrFail($resolved['entry'], $resolved['options']);
			if ($provider instanceof Result)
			{
				return $provider;
			}

			$denied = $this->denyContext($userId, $resolved['options']);
			if ($denied instanceof Result)
			{
				return $denied;
			}

			if (!$provider->isAvailable())
			{
				return $this->success(true);
			}

			$built = $this->createWithProvider(
				$resolved['entry'],
				$provider,
				$resolved['fillRecentItems'],
			);

			try
			{
				$this->recentItemWriter()->save($built, $prepared);
			}
			catch (RecentItemWriteException $exception)
			{
				return $this->failureFrom($exception->getSearchError());
			}

			return $this->success(true);
		});
	}

	public function getConfig(int $userId, mixed ...$ignored): Result
	{
		return $this->withUser($userId, function () use ($userId): Result {
			if (!$this->uiReady())
			{
				return $this->failure(SearchError::SEARCH_UNAVAILABLE);
			}

			$entities = [];
			foreach ($this->allowlist()->entries() as $entry)
			{
				$entities[] = [
					'id' => $entry->entityId(),
					'options' => array_keys($entry->schema()),
					'entityFields' => $entry->entityFieldNames(),
					'dialogFields' => $entry->dialogFieldNames(),
					'contexts' => [$entry->context()],
				];
			}

			$sections = new SectionList();

			return $this->success([
				'capabilities' => [
					'doSearch',
					'load',
					'saveRecentItems',
					'isComplete',
					'sections',
				],
				'entities' => $entities,
				'minSearchTokenSize' => Helper::getMinTokenSize(),
				'mentionSearchMinTokenSize' => RecentProvider::getMentionSearchMinTokenSize(),
				'isMentionInstantSearchAvailable' => Features::isMentionInstantSearchAvailable(),
				'sections' => [
					'search' => $sections->searchIds($userId),
					'forward' => $sections->forwardIds($userId),
				],
			]);
		});
	}

	protected function uiReady(): bool
	{
		return Loader::includeModule('ui')
			&& method_exists(Dialog::class, 'load')
			&& method_exists(Dialog::class, 'doSearch')
			&& method_exists(Dialog::class, 'saveRecentItems')
			&& method_exists(Dialog::class, 'addEntity');
	}

	protected function openProvider(AllowlistEntry $entry, array $options): BaseProvider
	{
		return $this->searchDialogs()->openProvider($entry, $options);
	}

	protected function createWithProvider(
		AllowlistEntry $entry,
		BaseProvider $provider,
		?bool $fillRecentItems,
	): Dialog
	{
		return $this->searchDialogs()->createWithProvider($entry, $provider, $fillRecentItems);
	}

	protected function recentItemWriter(): RecentItemWriter
	{
		return new RecentItemWriter();
	}

	private function searchDialogs(): SearchDialogFactory
	{
		return $this->searchDialogFactory ??= new SearchDialogFactory();
	}

	private function withUser(int $userId, callable $action): Result
	{
		$previous = Locator::getContext();
		Locator::setContext((new Context())->setUserId($userId));

		try
		{
			return $action();
		}
		finally
		{
			Locator::setContext($previous);
		}
	}

	/**
	 * @return array{entry: AllowlistEntry, options: array, fillRecentItems: ?bool}|Result
	 */
	private function resolveEntry(mixed $entityPayload, SearchInput $input): array|Result
	{
		$entityId = is_array($entityPayload) ? ($entityPayload['id'] ?? null) : null;
		if (!is_string($entityId) || $entityId === '')
		{
			return $this->failure(SearchError::SEARCH_ENTITY_NOT_ALLOWED);
		}

		$entry = $this->allowlist()->get($entityId);
		if ($entry === null)
		{
			return $this->failure(SearchError::SEARCH_ENTITY_NOT_ALLOWED);
		}

		$coerced = $input->coerceOptions(
			$entry,
			is_array($entityPayload) ? ($entityPayload['rawOptions'] ?? null) : null,
			is_array($entityPayload) ? ($entityPayload['fillRecentItems'] ?? null) : null,
		);
		if (!$coerced->isSuccess())
		{
			return $coerced;
		}

		$value = $coerced->getResult();
		$options = is_array($value) ? ($value['options'] ?? []) : [];
		$fillRecentItems = is_array($value) ? ($value['fillRecentItems'] ?? null) : null;

		return [
			'entry' => $entry,
			'options' => is_array($options) ? $options : [],
			'fillRecentItems' => is_bool($fillRecentItems) ? $fillRecentItems : null,
		];
	}

	/**
	 * @return list<string>
	 */
	private function words(mixed $clientWords, string $query): array
	{
		if (is_array($clientWords))
		{
			$kept = [];
			foreach ($clientWords as $word)
			{
				if (is_string($word) && $word !== '')
				{
					$kept[] = $word;
				}
			}

			if ($kept !== [])
			{
				return $kept;
			}
		}

		return QueryWords::fromQuery($query);
	}

	private function denyContext(int $userId, array $options): ?Result
	{
		$chatId = $options[SearchOptions::CONTEXT_CHAT_ID] ?? null;
		if (!is_int($chatId) || $chatId <= 0)
		{
			return null;
		}

		try
		{
			$access = Chat::getInstance($chatId)->checkAccess($userId);
		}
		catch (\Throwable)
		{
			return $this->failure(SearchError::SEARCH_CONTEXT_CHAT_ACCESS_DENIED);
		}

		if ($access->isSuccess() === false)
		{
			return $this->failure(SearchError::SEARCH_CONTEXT_CHAT_ACCESS_DENIED);
		}

		return null;
	}

	/**
	 * @param list<array{id: mixed, entityId: string}> $items
	 * @return list<array{id: mixed, entityId: string}>|Result
	 */
	private function prepareOwnItems(array $items, AllowlistEntry $entry, SearchInput $input): array|Result
	{
		$ownId = strtolower($entry->entityId());
		$prepared = [];
		foreach ($items as $item)
		{
			$entityId = $item['entityId'] ?? '';
			if (!is_string($entityId) || strtolower($entityId) !== $ownId)
			{
				continue;
			}

			$checked = $input->assertRecentItemId($item['id']);
			if (!$checked->isSuccess())
			{
				return $checked;
			}

			$prepared[] = [
				'id' => $checked->getResult(),
				'entityId' => $entry->entityId(),
			];
		}

		return $prepared;
	}

	private function openOrFail(AllowlistEntry $entry, array $options): BaseProvider|Result
	{
		try
		{
			return $this->openProvider($entry, $options);
		}
		catch (SearchDialogException $exception)
		{
			return $this->failureFrom($exception->getSearchError());
		}
	}

	private function blankDialog(): Dialog
	{
		return new Dialog([
			'id' => self::DIALOG_ID,
			'context' => self::DIALOG_CONTEXT,
		]);
	}

	private function allowlist(): object
	{
		// A test may addInstance a stand-in that is not this class. It still has get() and entries().
		return ServiceLocator::getInstance()->get(self::ALLOWLIST);
	}

	private function failure(string $code): Result
	{
		return $this->failureFrom(new SearchError($code));
	}

	private function failureFrom(SearchError $error): Result
	{
		$result = new Result();
		$result->addError($error);

		return $result;
	}

	private function success(mixed $value): Result
	{
		$result = new Result();
		$result->setResult($value);

		return $result;
	}
}
