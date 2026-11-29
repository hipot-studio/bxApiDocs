<?php

namespace Bitrix\Sign\Service\Integration\HumanResources;

use Bitrix\HumanResources\Item\HcmLink\Monitoring\CompanySummary;
use Bitrix\HumanResources\Item\HcmLink\Monitoring\ExchangeSummary;

/**
 * The summary of the exchange with 1C in the shape the portal answers with. The only place that shape
 * is born: the reading action and the page of the monitoring both call it, so the first drawing and
 * every refresh of it show one and the same thing.
 *
 * The answer holds the counters of the summary window - the ones the page is signed with - and the
 * verdict of the company. The counters of the verdict window and the cancels of the agent stay inside
 * the verdict: they are its arithmetic and not the numbers of the period. Neither a document nor an
 * employee is named here at all, although the jobs the summary is built of know both of them.
 */
class HcmLinkMonitoringPresenter
{
	/** The times are machine-readable, the way the other answers of the module write them. */
	private const DATE_FORMAT = \DateTimeInterface::ATOM;

	/**
	 * @return array{
	 *     portalHealth: ?string,
	 *     collectedAt: string,
	 *     companies: list<array{
	 *         id: int, title: string, health: string, lastAnswerAt: ?string, waiting: int,
	 *         notPickedUp: int, inProgress: int, unfinished: int, canceled: int, done: int, total: int,
	 *     }>,
	 * }
	 */
	public function toArray(ExchangeSummary $summary): array
	{
		return [
			'portalHealth' => $summary->portalHealth()?->value,
			'collectedAt' => $summary->collectedAt->format(self::DATE_FORMAT),
			'companies' => array_map($this->presentCompany(...), array_values($summary->companies)),
		];
	}

	private function presentCompany(CompanySummary $company): array
	{
		$counters = $company->counters;

		return [
			'id' => $company->companyId,
			'title' => $company->companyTitle,
			'health' => $company->health()->value,
			'lastAnswerAt' => $company->lastAnswerAt?->format(self::DATE_FORMAT),
			'waiting' => $counters->waiting,
			'notPickedUp' => $counters->notPickedUp,
			'inProgress' => $counters->inProgress,
			'unfinished' => $counters->unfinished,
			'canceled' => $counters->canceled,
			'done' => $counters->done,
			'total' => $counters->total(),
		];
	}
}
