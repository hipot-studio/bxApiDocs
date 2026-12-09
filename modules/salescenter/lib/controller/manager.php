<?php

namespace Bitrix\SalesCenter\Controller;

use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Main\Error;
use Bitrix\SalesCenter\Driver;
use Bitrix\SalesCenter\Fields;
use Bitrix\SalesCenter\Integration\CrmManager;

class Manager extends Base
{
	/**
	 * @return array
	 */
	public function getConfigAction()
	{
		return Driver::getInstance()->getManagerParams();
	}

	public function addAnalyticAction()
	{

	}

	public function getFieldsMapAction(): ?array
	{
		$fields = Driver::getInstance()->getFieldsManager()->getFieldsMap();

		return [
			'fields' => $fields,
		];
	}

	public function getPageUrlAction(int $pageId, array $entities): ?array
	{
		$page = \Bitrix\SalesCenter\Model\PageTable::getById($pageId)->fetchObject();
		if(!$page)
		{
			$this->addError(new Error('Page with id '.$pageId.' not found'));
			return null;
		}

		$pageUrl = $page->getUrl();

		$crmManager = CrmManager::getInstance();
		if($crmManager->isEnabled())
		{
			$ids = [];
			$entityCodes = $this->getCrmEntityCodes();

			foreach($this->normalizeCrmEntities($entities) as $entityTypeId => $entityId)
			{
				if (!$crmManager->canReadOwnerEntity($entityId, $entityTypeId))
				{
					$this->addError(ErrorCode::getAccessDeniedError());

					return null;
				}

				$ids[$entityCodes[$entityTypeId]] = $entityId;
			}

			if(!empty($ids))
			{
				$pageUrl = $this->createFieldsManager()
					->setAccessChecker($this->getFieldsAccessChecker($crmManager))
					->setIds($ids)
					->getUrlWithParameters($page)
				;
			}
		}

		return [
			'pageUrl' => $pageUrl,
		];
	}

	protected function createFieldsManager(): Fields\Manager
	{
		// A dedicated instance keeps the access checker and loaded data out of the shared Driver manager.
		return new Fields\Manager();
	}

	/**
	 * @return array<int, int> entity type id => entity id
	 */
	private function normalizeCrmEntities(array $entities): array
	{
		$allowedTypeIds = array_keys($this->getCrmEntityCodes());
		$result = [];

		foreach ($entities as $entityTypeId => $entityId)
		{
			$entityTypeId = (int)$entityTypeId;
			if (!in_array($entityTypeId, $allowedTypeIds, true))
			{
				continue;
			}

			$entityId = filter_var($entityId, FILTER_VALIDATE_INT);
			if ($entityId === false || $entityId <= 0)
			{
				continue;
			}

			$result[$entityTypeId] = $entityId;
		}

		return $result;
	}

	/**
	 * @return array<int, string> entity type id => fields entity code
	 */
	private function getCrmEntityCodes(): array
	{
		return [
			\CCrmOwnerType::Deal => 'DEAL',
			\CCrmOwnerType::Contact => 'CONTACT',
			\CCrmOwnerType::Company => 'COMPANY',
		];
	}

	private function getFieldsAccessChecker(CrmManager $crmManager): \Closure
	{
		$crmEntityTypeIds = array_flip($this->getCrmEntityCodes());

		return static function (Fields\Entity $entity, int $entityId) use ($crmManager, $crmEntityTypeIds): bool {
			$entityTypeId = $crmEntityTypeIds[$entity->getCode()] ?? null;
			if ($entityTypeId !== null)
			{
				return $crmManager->canReadOwnerEntity($entityId, $entityTypeId);
			}

			// Employee fields (current user, responsible) are not covered by CRM permissions.
			return $entity instanceof Fields\Entity\User;
		};
	}
}
