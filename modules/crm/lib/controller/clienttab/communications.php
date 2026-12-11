<?php

namespace Bitrix\Crm\Controller\ClientTab;

use Bitrix\Crm\Binding\OwnerBindingFilter;
use Bitrix\Crm\Component\EntityDetails\ClientContacts\ClientHeaderPreparer;
use Bitrix\Crm\Controller\Base;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\MessageSender\Channel\ChannelRepository;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Engine\ActionFilter;
use CCrmComponentHelper;
use CCrmOwnerType;

/**
 * The receivers of messages and the addresses of the header of a card, refreshed after a save of the block "Client"
 * in the mode of the window: the block has the data of 10 contacts only, so the page asks the server for them with
 * the same calculation as at the opening of the card.
 */
final class Communications extends Base
{
	protected function getDefaultPreFilters(): array
	{
		$filters = parent::getDefaultPreFilters();
		$filters[] = new ActionFilter\Scope(ActionFilter\Scope::AJAX);

		return $filters;
	}

	/**
	 * crm.api.clienttab.communications.get
	 * receivers - as ChannelRepository::createWithPermissions()->getToList() of the opening (receiversJSONString),
	 * header - {"PHONE"?: {"<typeId>_<id>": [records]}, "EMAIL"?: ..., "IM"?: ...} as at the opening of the card.
	 */
	public function getAction(int $ownerEntityTypeId, int $ownerEntityId): ?array
	{
		if (!OwnerBindingFilter::isSupported(CCrmOwnerType::Contact, $ownerEntityTypeId))
		{
			$this->addError(ErrorCode::getEntityTypeNotSupportedError($ownerEntityTypeId));

			return null;
		}
		if ($ownerEntityId <= 0)
		{
			$this->addError(ErrorCode::getRequiredArgumentMissingError('ownerEntityId'));

			return null;
		}

		$owner = new ItemIdentifier($ownerEntityTypeId, $ownerEntityId);
		$canRead = Container::getInstance()
			->getUserPermissions($this->getCurrentUserId())
			->item()
			->canReadItemIdentifier($owner)
		;
		if (!$canRead)
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}

		return [
			// as receiversJSONString of the opening: without the values of the types closed to the reader
			'receivers' => CCrmComponentHelper::filterClosedMultifieldReceivers(
				ChannelRepository::createWithPermissions($owner)->getToList(),
			),
			'header' => (new ClientHeaderPreparer())->prepareForOwner($owner),
		];
	}

	private function getCurrentUserId(): int
	{
		return Container::getInstance()->getContext()->getUserId();
	}
}
