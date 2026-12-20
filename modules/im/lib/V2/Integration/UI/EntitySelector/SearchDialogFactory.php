<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\UI\EntitySelector;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\UI\EntitySelector\BaseProvider;
use Bitrix\UI\EntitySelector\Dialog;
use Bitrix\UI\EntitySelector\Entity;

class SearchDialogFactory
{
	private array $providerOptions = [];

	public function create(AllowlistEntry $entry, array $options, ?bool $fillRecentItems): Dialog
	{
		$provider = $this->openProvider($entry, $options);
		if (!$provider->isAvailable())
		{
			return $this->blankDialog();
		}

		return $this->createWithProvider($entry, $provider, $fillRecentItems);
	}

	public function openProvider(AllowlistEntry $entry, array $options): BaseProvider
	{
		$class = $entry->providerClass();
		$allowlist = $this->allowlist();
		try
		{
			$allowlist->assertProviderClass($class);
		}
		catch (\Throwable $exception)
		{
			throw new SearchDialogException(
				new SearchError(SearchError::SEARCH_ENTITY_NOT_ALLOWED),
				$exception,
			);
		}

		$this->providerOptions = $options;

		try
		{
			return new $class($options);
		}
		catch (\Throwable $exception)
		{
			// A missed option type becomes TypeError inside the provider. The text stays off the error.
			throw new SearchDialogException(
				new SearchError(SearchError::SEARCH_INPUT_INVALID),
				$exception,
			);
		}
	}

	public function createWithProvider(
		AllowlistEntry $entry,
		BaseProvider $provider,
		?bool $fillRecentItems,
	): Dialog
	{
		$dialog = $this->blankDialog();
		$fields = [
			'id' => $entry->entityId(),
			'dynamicLoad' => true,
			'dynamicSearch' => true,
			'options' => $this->providerOptions,
		];
		if (is_bool($fillRecentItems))
		{
			$fields['fillRecentItems'] = $fillRecentItems;
		}

		$entity = new Entity($fields);
		$entity->setProvider($provider);
		$dialog->addEntity($entity);

		return $dialog;
	}

	private function blankDialog(): Dialog
	{
		return new Dialog([
			'id' => 'im-chat-search',
			'context' => 'IM_CHAT_SEARCH',
		]);
	}

	private function allowlist(): EntitySelectorAllowlist
	{
		$located = ServiceLocator::getInstance()->get('Im.Search.EntitySelectorAllowlist');
		if ($located instanceof EntitySelectorAllowlist)
		{
			return $located;
		}

		// A test stand-in may only implement get() and entries(). The class rule stays here.
		return new EntitySelectorAllowlist();
	}
}
