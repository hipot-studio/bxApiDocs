<?php

namespace Bitrix\Crm\Service\Timeline\Item\LogMessage\Binding;

use Bitrix\Crm\Service\Timeline\Item\AssociatedEntityModel;
use Bitrix\Crm\Service\Timeline\Layout\Common\Icon;
use Bitrix\Crm\Service\Timeline\Item\LogMessage;
use Bitrix\Crm\Service\Timeline\Layout\Action\Redirect;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\ContentBlockFactory;
use Bitrix\Crm\Service\Timeline\Layout\Body\ContentBlock\LineOfTextBlocks;
use Bitrix\Main\Web\Uri;

abstract class Base extends LogMessage
{
	public function getIconCode(): ?string
	{
		return Icon::RELATION;
	}

	final public function getContentBlocks(): ?array
	{
		$result = [];

		/** @var AssociatedEntityModel $model */
		$model = $this->getAssociatedEntityModel();

		// The bound record is a client closed to the reader: the entry stays and names a hidden client.
		$boundTypeId = (int)$this->getModel()->getAssociatedEntityTypeId();
		$isHidden = in_array($boundTypeId, [\CCrmOwnerType::Contact, \CCrmOwnerType::Company], true)
			&& $this->isClientHidden($boundTypeId, (int)$this->getModel()->getAssociatedEntityId())
		;

		$result['content'] = (new LineOfTextBlocks())
			->addContentBlock(
				'title',
				ContentBlockFactory::createTitle((string)$model->get('ENTITY_TYPE_CAPTION'))
			)
			->addContentBlock(
				'data',
				ContentBlockFactory::createTextOrLink(
					$isHidden ? $this->getHiddenClientTitle() : (string)$model->get('TITLE'),
					$isHidden || empty($model->get('SHOW_URL'))
						? null
						: new Redirect(new Uri($model->get('SHOW_URL')))
				)->setIsBold(true)
			);

		return $result;
	}
}
