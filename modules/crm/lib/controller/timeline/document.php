<?php

namespace Bitrix\Crm\Controller\Timeline;

use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Security\EntityAuthorization;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Timeline\TimelineType;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;

class Document extends \Bitrix\Crm\Controller\Base
{
	public function deleteAction(int $id, int $ownerTypeId, int $ownerId): ?bool
	{
		if ($id <= 0)
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}

		if (!$this->isBindingToldToReader($ownerTypeId, $ownerId))
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}

		$resultBind = \Bitrix\Crm\Timeline\Entity\TimelineBindingTable::getList(
			[
				'filter' => ['=OWNER_ID' => $id],
			]
		);

		$isExistBinding = false;
		$bindings = [];
		while ($bindData = $resultBind->fetch())
		{
			if ((int)$bindData['ENTITY_TYPE_ID'] === $ownerTypeId && (int)$bindData['ENTITY_ID'] === $ownerId)
			{
				$isExistBinding = true;
			}
			$bindings[] = $bindData;
		}

		if (!$isExistBinding)
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}

		if (!\Bitrix\Crm\Security\EntityAuthorization::checkUpdatePermission($ownerTypeId, $ownerId))
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}
		$entry = \Bitrix\Crm\Timeline\DocumentEntry::getByID($id);
		if ($entry['TYPE_ID'] != TimelineType::DOCUMENT)
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}

		if (count($bindings) > 1)
		{
			$deleteResult = \Bitrix\Crm\Timeline\Entity\TimelineBindingTable::delete([
				'OWNER_ID' => $id,
				'ENTITY_ID' => $ownerId,
				'ENTITY_TYPE_ID' => $ownerTypeId,
			]);
			if (!$deleteResult->isSuccess())
			{
				$this->addErrors($deleteResult->getErrors());

				return null;
			}

			\Bitrix\Crm\Timeline\DocumentController::getInstance()->sendPullEventOnDelete(
				new \Bitrix\Crm\ItemIdentifier($ownerTypeId, $ownerId),
				$id
			);

			return true;
		}
		else
		{
			$result = new \Bitrix\Main\Result();
			if (\Bitrix\Crm\Integration\DocumentGeneratorManager::getInstance()->isEnabled())
			{
				if (is_array($entry) && isset($entry['SETTINGS']) && isset($entry['SETTINGS']['DOCUMENT_ID']))
				{
					$documentId = $entry['SETTINGS']['DOCUMENT_ID'];
					// the document may be gone without an event, e.g. documentgenerator was reinstalled with its tables
					if (\Bitrix\DocumentGenerator\Model\DocumentTable::getById($documentId)->fetch())
					{
						$permissions = \Bitrix\DocumentGenerator\Driver::getInstance()->getUserPermissions();
						if ($permissions->canModifyDocument($documentId))
						{
							$result = \Bitrix\DocumentGenerator\Model\DocumentTable::delete($documentId);
						}
						else
						{
							$this->addError(ErrorCode::getAccessDeniedError());

							return null;
						}
					}
				}
			}
			if ($result->isSuccess())
			{
				\Bitrix\Crm\Timeline\DocumentEntry::delete($id);
				\Bitrix\Crm\Timeline\DocumentController::getInstance()->onDelete(
					$id, [
						'ENTITY_TYPE_ID' => $ownerTypeId,
						'ENTITY_ID' => $ownerId,
					]
				);

				return true;
			}
			else
			{
				$this->addErrors($result->getErrors());
			}
		}

		return null;
	}

	/**
	 * Whether a record is bound to a document of the feed is told to the one who may read or change the record. To
	 * a reader a client may be closed to, any other record is refused the same way bound or not.
	 */
	private function isBindingToldToReader(int $ownerTypeId, int $ownerId): bool
	{
		$readerId = (int)Container::getInstance()->getContext()->getUserId();

		return !FormActivityConcealment::forHitReader($readerId)->mayClose()
			|| EntityAuthorization::checkReadPermission($ownerTypeId, $ownerId)
			|| EntityAuthorization::checkUpdatePermission($ownerTypeId, $ownerId)
		;
	}
}
