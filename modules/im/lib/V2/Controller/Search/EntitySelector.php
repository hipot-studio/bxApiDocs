<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Controller\Search;

use Bitrix\Im\V2\Controller\BaseController;
use Bitrix\Im\V2\Integration\UI\EntitySelector\EntitySelectorService;
use Bitrix\Im\V2\Result;
use Bitrix\Main\Engine\ActionFilter\Scope;

class EntitySelector extends BaseController
{
	public function getAutoWiredParameters(): array
	{
		// Base sources would bind chat and message.
		return [];
	}

	public function configureActions(): array
	{
		return [
			'doSearch' => $this->restActionConfig(),
			'load' => $this->restActionConfig(),
			'saveRecentItems' => $this->restActionConfig(),
			'getConfig' => $this->restActionConfig(),
		];
	}

	public function doSearchAction($dialog = null, $searchQuery = null): ?array
	{
		return $this->values(
			$this->service()->doSearch((int)$this->getCurrentUser()->getId(), $dialog, $searchQuery),
		);
	}

	public function loadAction($dialog = null): ?array
	{
		return $this->values(
			$this->service()->load((int)$this->getCurrentUser()->getId(), $dialog),
		);
	}

	public function saveRecentItemsAction($dialog = null, $recentItems = null): ?bool
	{
		$result = $this->service()->saveRecentItems(
			(int)$this->getCurrentUser()->getId(),
			$dialog,
			$recentItems,
		);
		if ($result->isSuccess() === false)
		{
			$this->addResultErrors($result);

			return null;
		}

		return true;
	}

	public function getConfigAction(): ?array
	{
		return $this->values(
			$this->service()->getConfig((int)$this->getCurrentUser()->getId()),
		);
	}

	protected function service(): EntitySelectorService
	{
		return new EntitySelectorService();
	}

	private function restActionConfig(): array
	{
		return [
			'+prefilters' => [
				new Scope(Scope::REST),
			],
		];
	}

	private function values(Result $result): ?array
	{
		if ($result->isSuccess() === false)
		{
			$this->addResultErrors($result);

			return null;
		}

		$value = $result->getResult();

		return is_array($value) ? $value : null;
	}

	private function addResultErrors(Result $result): void
	{
		foreach ($result->getErrors() as $error)
		{
			$this->addError($error);
		}
	}
}
