<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\AiSummary;

use Bitrix\Crm\Binding\EntityBinding;
use Bitrix\Crm\Item;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\Summary\SummaryConcealment;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use CCrmOwnerType;

final class LeadSummaryTargetResolver
{
	public const ERROR_ACCESS_DENIED = 'SUMMARY_ACCESS_DENIED';

	/** @return Result Success carries ['target' => LeadSummaryTarget]. */
	public function resolve(int $leadId, int $userId): Result
	{
		$result = new Result();
		if ($leadId <= 0 || $userId <= 0)
		{
			return $this->refuse($result);
		}

		$container = Container::getInstance();
		$permissions = $container->getUserPermissions($userId)->item();
		if (!$permissions->canRead(CCrmOwnerType::Lead, $leadId))
		{
			return $this->refuse($result);
		}

		$lead = $container->getFactory(CCrmOwnerType::Lead)?->getItem($leadId, [
			Item::FIELD_NAME_ID,
			Item::FIELD_NAME_COMPANY_ID,
			Item::FIELD_NAME_CONTACT_BINDINGS,
		]);
		if ($lead === null)
		{
			return $this->refuse($result);
		}

		$contactId = EntityBinding::getPrimaryEntityID(CCrmOwnerType::Contact, $lead->getContactBindings());
		$companyId = (int)$lead->getCompanyId();
		$target = match (true)
		{
			$contactId > 0 => new ItemIdentifier(CCrmOwnerType::Contact, $contactId),
			$companyId > 0 => new ItemIdentifier(CCrmOwnerType::Company, $companyId),
			default => new ItemIdentifier(CCrmOwnerType::Lead, $leadId),
		};

		if (
			$target->getEntityTypeId() !== CCrmOwnerType::Lead
			&& (
				!$permissions->canRead($target->getEntityTypeId(), $target->getEntityId())
				|| (new SummaryConcealment($userId))->isClientClosed(
					CCrmOwnerType::Lead, null, $target->getEntityTypeId(),
				)
			)
		)
		{
			return $this->refuse($result);
		}

		return $result->setData(['target' => new LeadSummaryTarget($leadId, $target)]);
	}

	private function refuse(Result $result): Result
	{
		return $result->addError(new Error('The summary source is unavailable', self::ERROR_ACCESS_DENIED));
	}
}
