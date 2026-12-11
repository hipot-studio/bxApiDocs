<?php

namespace Bitrix\Crm\Service\Operation\Dynamic;

use Bitrix\Crm\Feature\SmartProcessPerson;
use Bitrix\Crm\Item;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Service\Operation;
use Bitrix\Crm\Service\Operation\CopyResult;
use Bitrix\Crm\Service\Operation\TransactionWrapper;
use Bitrix\Crm\Service\PersonPhotoService;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Result;

class Copy extends Operation\Copy implements PhotoOperationInterface
{
	use LifecycleTrait;

	private bool $photoCopyRequested = false;
	private ?string $copyPhotoRootOutcome = null;

	public function launch(): Result
	{
		$this->photoCopyRequested = $this->requiresPhotoRoot();
		if ($this->photoCopyRequested)
		{
			if (!TransactionWrapper::canRunPhotoRoot())
			{
				return (new CopyResult())->addErrors($this->photo()->photoError('PHOTO_STORAGE_FAILED')->getErrors());
			}
			$factory = Container::getInstance()->getFactory($this->item->getEntityTypeId());
			$target = $factory->createItem(['CATEGORY_ID' => (int)$this->item->getCategoryId()]);
			$locator = ServiceLocator::getInstance();
			$service = $locator->has(PersonPhotoService::class) ? $locator->get(PersonPhotoService::class)
				: new PersonPhotoService();
			$preflight = $service->preflightCopyForOperation(
				ItemIdentifier::createByItem($this->item), $target, $this,
			);
			if (!$preflight->isSuccess())
			{
				return (new CopyResult())->addErrors($preflight->getErrors());
			}
		}

		$result = $this->photoCopyRequested ? $this->launchCore() : parent::launch();

		return $this->changeResultClass($result, CopyResult::class);
	}

	public function requiresPhotoRoot(): bool
	{
		if (!$this->photo()->hasManagedPhoto() || !SmartProcessPerson::isEnabled() || $this->item->isNew()
			|| !\Bitrix\Main\Loader::includeModule('disk'))
		{
			return false;
		}
		$factory = Container::getInstance()->getFactory($this->item->getEntityTypeId());
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$current = $factory?->getItem($this->item->getId(), ['ID', 'PHOTO', 'CATEGORY_ID']);

			return $factory instanceof Factory\Dynamic && $factory->isPersonEnabled()
				&& $current !== null && (int)$current->get('PHOTO') > 0;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function getPhotoRootOutcome(): ?string
	{
		return $this->copyPhotoRootOutcome;
	}

	protected function runSave(callable $save): Result
	{
		return $save();
	}

	protected function save(): Result
	{
		return parent::save();
	}

	protected function launchCopyAddOperation(Operation\Add $operation): Result
	{
		if ($this->photoCopyRequested)
		{
			return $operation instanceof PhotoOperationInterface
				? $operation->launchWithPhotoCopyFrom(ItemIdentifier::createByItem($this->item))
				: $this->photo()->photoError('PHOTO_STORAGE_FAILED');
		}

		return parent::launchCopyAddOperation($operation);
	}

	protected function getCopyAddOutcome(Operation\Add $operation): ?string
	{
		return $this->copyPhotoRootOutcome = $operation instanceof PhotoOperationInterface
			? $operation->getPhotoRootOutcome() : null;
	}

	protected function prepareCopyData(array $data, Item $copy): array
	{
		unset($data['PHOTO']);
		if ($copy->hasField('PHOTO'))
		{
			$copy->set('PHOTO', 0);
		}

		return $data;
	}
}
