<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Summary;

use Bitrix\Crm\V2\Internal\Entity\Summary\SectionState;
use Bitrix\Crm\V2\Internal\Entity\Summary\SummaryResult;
use Bitrix\Crm\V2\Internal\Entity\Summary\SummarySection;
use Bitrix\Crm\V2\Internal\Integration\AiAssistant\Mcp\Access\SummaryAvailability;
use Bitrix\Crm\V2\Internal\Service\AiSummary\LeadSummaryTargetResolver;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use CCrmOwnerType;

class LeadSummaryService
{
	public const ERROR_DISABLED = 'SUMMARY_DISABLED_ON_PORTAL';

	private readonly LeadProfileReader $profile;
	private readonly LeadCommunicationsReader $communications;
	private readonly LeadOpenLineReader $openLines;

	public function __construct(
		?LeadProfileReader $profile = null,
		?LeadCommunicationsReader $communications = null,
		?LeadOpenLineReader $openLines = null,
		private readonly SummaryAvailability $availability = new SummaryAvailability(),
	)
	{
		$this->profile = $profile ?? new LeadProfileReader();
		$this->communications = $communications ?? new LeadCommunicationsReader();
		$this->openLines = $openLines ?? new LeadOpenLineReader();
	}

	public function collect(int $leadId, int $userId, ?int $chatId = null): Result
	{
		if (!$this->availability->isEnabledOnPortal())
		{
			return (new Result())->addError(new Error('The summary is disabled on the portal', self::ERROR_DISABLED));
		}
		$result = $this->resolveTarget($leadId, $userId);
		if (!$result->isSuccess())
		{
			return $result;
		}
		$target = $result->getData()['target']->item;
		if ($target->getEntityTypeId() !== CCrmOwnerType::Lead)
		{
			return $this->collectClient($target->getEntityTypeId(), $target->getEntityId(), $userId);
		}
		$sections = [
			'profile' => $this->profile->read($leadId, new SummaryConcealment($userId)),
			'communications' => $this->communications->read($leadId, $userId),
			'openLines' => $this->openLines->read($leadId, $userId, $chatId),
		];
		$restricted = array_filter($sections,
			static fn(SummarySection $section): bool => $section->state === SectionState::Restricted);

		return (new Result())->setData(['summary' => new SummaryResult('lead', $leadId, $sections, $restricted !== [])]);
	}

	protected function resolveTarget(int $leadId, int $userId): Result
	{
		return (new LeadSummaryTargetResolver())->resolve($leadId, $userId);
	}

	protected function collectClient(int $entityTypeId, int $entityId, int $userId): Result
	{
		return (new ClientSummaryService())->collect($entityTypeId, $entityId, $userId, leadOrigin: true);
	}
}
