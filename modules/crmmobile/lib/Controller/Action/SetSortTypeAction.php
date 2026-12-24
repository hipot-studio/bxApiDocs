<?php


namespace Bitrix\CrmMobile\Controller\Action;


use Bitrix\Crm\Kanban\Entity;
use Bitrix\Crm\Service\Container;
use Bitrix\CrmMobile\Controller\Action;
use Bitrix\Mobile\Trait\PublicErrorsTrait;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

class SetSortTypeAction extends Action
{
	use PublicErrorsTrait;

	public function run(string $type, int $entityTypeId, ?int $categoryId = 0): ?array
	{
		$this->checkModules();
		if ($this->hasErrors())
		{
			return $this->showErrors();
		}

		if ($categoryId === null)
		{
			$categoryId = 0;
		}

		$result = $this->setSortType($type, $entityTypeId, $categoryId);
		if (!$result->isSuccess())
		{
			$errors = $this->markErrorsAsPublic($result->getErrors());
			$this->addErrors($errors);
		}

		return null;
	}

	private function setSortType(string $type, int $entityTypeId, int $categoryId): Result
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		$instance = $factory?->isLastActivityEnabled() ? Entity::getInstance($factory->getEntityName()) : null;
		if (!$instance)
		{
			$entityName = $factory?->getEntityName() ?? \CCrmOwnerType::ResolveName($entityTypeId);
			$result = new Result();
			$result->addError(
				new Error('Sort in ' . $entityName . ' not supported')
			);

			return $result;
		}

		return $instance
			->setCategoryId($categoryId)
			->setCurrentSortType($type)
		;
	}
}
