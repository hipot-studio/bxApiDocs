<?php

namespace Bitrix\Sender\Integration\Crm\ReturnCustomer;

use Bitrix\Crm\DealTable;
use Bitrix\Crm\LeadTable;
use Bitrix\Crm\PhaseSemantics;

/**
 * Successful history of a CRM client: a won deal or a converted lead.
 * The sales generator creates repeated deals and leads only for such clients.
 */
final class ClientHistory
{
	public function hasSuccess(int $companyId, int $contactId, int $leadId = 0): bool
	{
		$owners = [];
		if ($companyId > 0)
		{
			$owners['=COMPANY_ID'] = $companyId;
		}
		if ($contactId > 0)
		{
			$owners['=CONTACT_ID'] = $contactId;
		}

		if ($owners && $this->hasWonDeal($this->buildOwnerFilter($owners)))
		{
			return true;
		}

		if ($leadId > 0)
		{
			$owners['=ID'] = $leadId;
		}

		return $owners && $this->hasConvertedLead($this->buildOwnerFilter($owners));
	}

	private function buildOwnerFilter(array $owners): array
	{
		if (count($owners) === 1)
		{
			return $owners;
		}

		$filter = ['LOGIC' => 'OR'];
		foreach ($owners as $field => $value)
		{
			$filter[] = [$field => $value];
		}

		return [$filter];
	}

	private function hasWonDeal(array $ownerFilter): bool
	{
		$row = DealTable::getRow([
			'select' => ['ID'],
			'filter' => $ownerFilter + ['=STAGE_SEMANTIC_ID' => PhaseSemantics::SUCCESS],
			'limit' => 1,
		]);

		return $row !== null;
	}

	private function hasConvertedLead(array $ownerFilter): bool
	{
		$row = LeadTable::getRow([
			'select' => ['ID'],
			'filter' => $ownerFilter + ['=STATUS_SEMANTIC_ID' => PhaseSemantics::SUCCESS],
			'limit' => 1,
		]);

		return $row !== null;
	}
}
