<?php

namespace Bitrix\TimemanMobile\Infrastructure\Controllers;

use Bitrix\Main\Application;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Timeman\V2\Infrastructure\Controller;
use Bitrix\Timeman\V2\Public\Command\FullReport\AddCommand;
use Bitrix\Timeman\V2\Public\Command\FullReport\SendCommand;
use Bitrix\Timeman\V2\Public\Dto\FullReport\FullReport as FullReportDto;
use Bitrix\Timeman\V2\Public\Dto\FullReport\UserReports;
use Bitrix\Timeman\V2\Public\Dto\FullReport\UserReportsPage;
use Bitrix\Timeman\V2\Public\Provider\FullReportProvider;
use Bitrix\TimemanMobile\Infrastructure\Controllers\ActionFilters\IntranetOnlyFilter;
use Bitrix\TimemanMobile\Infrastructure\Controllers\Trait\ReportSettingsPayloadTrait;
use Bitrix\TimemanMobile\Internal\Integration\Timeman\FullReportAccess;
use Bitrix\TimemanMobile\Internal\Integration\Timeman\FullReportMark;
use Bitrix\TimemanMobile\Internal\Integration\Timeman\FullReportSend;

class FullReport extends Base
{
	use ReportSettingsPayloadTrait;

	private const ITEM_TYPE_USER = 'WorkReportUser';
	private const ITEM_TYPE_ROW = 'WorkReportRow';

	/**
	 * The decision of the AI reports layer travels as an action of its own, and the mark of the old scheme
	 * names which one. The unconfirmed mark is left out: that layer has no action writing it, so a report
	 * returned to the unconfirmed state stays with the writer of the old scheme.
	 */
	private const AI_LAYER_MARK_ACTIONS = [
		'G' => 'approve',
		'B' => 'disapprove',
		'N' => 'reject',
	];

	/**
	 * The filter of the user type is not an attribute: on an action of configureActions() the engine rejects one
	 * as "Configuration is multiple". As a default pre-filter it also covers the actions added later.
	 */
	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new IntranetOnlyFilter(),
		];
	}

	/**
	 * The client sends the payload as JSON, and only this filter unpacks such a body into action parameters.
	 * The module base controller is not a JsonController, and the other actions here declare no parameters of
	 * their own: they forward to timeman, where the same filter is already in place.
	 */
	public function configureActions(): array
	{
		return [
			'getReport' => [
				'+prefilters' => [
					new ActionFilter\ContentType([ActionFilter\ContentType::JSON]),
				],
			],
			'getDiscussionUrl' => [
				'+prefilters' => [
					new ActionFilter\ContentType([ActionFilter\ContentType::JSON]),
				],
			],
			'setMark' => [
				'+prefilters' => [
					new ActionFilter\ContentType([ActionFilter\ContentType::JSON]),
				],
			],
			'submit' => [
				'+prefilters' => [
					new ActionFilter\ContentType([ActionFilter\ContentType::JSON]),
				],
			],
			'submitForPeriod' => [
				'+prefilters' => [
					new ActionFilter\ContentType([ActionFilter\ContentType::JSON]),
				],
			],
		];
	}

	/**
	 * @ajaxAction timemanmobile.FullReport.getUserReports
	 */
	public function getUserReportsAction(): ?array
	{
		$result = $this->forward(
			Controller\FullReport::class,
			'getUserReports',
		);

		if (!$this->errorCollection->isEmpty())
		{
			return null;
		}

		return [
			'items' => $result ? $result->toArray() : [],
		];
	}

	/**
	 * A single report addressed by its id, the way a notification and a link address one. The owner named by
	 * the client is a hint and never a proof of access: named or restored from the stored row, he is checked
	 * against that row by the report domain of timeman, which answers the right to read his worktime.
	 *
	 * The card reads the same settings envelope as the draft and the review list, so it travels along.
	 *
	 * @ajaxAction timemanmobile.FullReport.getReport
	 */
	public function getReportAction(
		#[PositiveNumber]
		int $reportId,
		int $userId = 0,
	): ?array
	{
		$ownerId = $userId > 0 ? $userId : FullReportMark::ownerIdOf($reportId);
		if ($ownerId <= 0)
		{
			$this->addError(new Error('Report not found.', 'REPORT_NOT_FOUND'));

			return null;
		}

		$result = $this->forward(
			Controller\FullReport::class,
			'getUserReport',
			[
				'reportId' => $reportId,
				'userId' => $ownerId,
			],
		);

		if (!$this->errorCollection->isEmpty())
		{
			return null;
		}

		$payload = $result?->toArray();
		if ($payload === null)
		{
			return null;
		}

		return [
			'report' => $payload,
			'settings' => $this->getReportSettingsPayload(),
		];
	}

	/**
	 * @ajaxAction timemanmobile.FullReport.getReportToSend
	 */
	public function getReportToSendAction(): ?array
	{
		$result = $this->forward(
			Controller\FullReport::class,
			'getReportToSend',
			[
				'force' => true,
				'withDraftFallback' => true,
			],
		);

		if (!$this->errorCollection->isEmpty())
		{
			return null;
		}

		$payload = $result?->toArray();
		if ($payload === null)
		{
			return null;
		}

		return [
			'report' => $payload,
			'settings' => [
				...$this->getReportSettingsPayload(),
				'canSubmitForPeriod' => $this->canSubmitForPeriod(),
			],
		];
	}

	/**
	 * @ajaxAction timemanmobile.FullReport.getReportSettings
	 */
	public function getReportSettingsAction(): array
	{
		return [
			'settings' => $this->getReportSettingsPayload(),
		];
	}

	/**
	 * @ajaxAction timemanmobile.FullReport.getSubordinateUserReports
	 */
	public function getSubordinateUserReportsAction(): ?array
	{
		$result = $this->forward(
			Controller\FullReport::class,
			'getSubordinateUserReports',
		);

		if (!$this->errorCollection->isEmpty())
		{
			return null;
		}

		$settings = $this->getReportSettingsPayload();

		if (!$result instanceof UserReportsPage)
		{
			return [
				'items' => [],
				'hasMore' => false,
				'nextOffset' => null,
				'settings' => $settings,
			];
		}

		return [
			'items' => $this->flattenUserReportsPage($result),
			'hasMore' => $result->hasMore,
			'nextOffset' => $result->nextOffset,
			'settings' => $settings,
		];
	}

	/**
	 * @ajaxAction timemanmobile.FullReport.getDiscussionUrl
	 */
	public function getDiscussionUrlAction(
		#[PositiveNumber]
		int $reportId,
	): array
	{
		// A missing entry and an entry the user may not read are both answered with null by design.
		return [
			'url' => (new FullReportProvider())->getDiscussionUrl(
				$reportId,
				(int)$this->getCurrentUser()?->getId(),
			),
		];
	}

	/**
	 * Manager decision. Every decision of the mobile client comes here, whatever scheme the client itself
	 * reads, because the scheme a decision belongs to is the one the OWNER of the report reads: the AI
	 * reports setting is answered per department, so a manager and his subordinate may well read different
	 * ones. Written into the scheme of the manager, a decision on a report of the old scheme would leave
	 * the livefeed entry of that report and its author untouched.
	 *
	 * @ajaxAction timemanmobile.FullReport.setMark
	 */
	public function setMarkAction(
		#[PositiveNumber]
		int $reportId,
		string $mark,
	): bool
	{
		$aiLayerAction = $this->aiLayerActionFor($reportId, $mark);
		if ($aiLayerAction !== null)
		{
			// The decision of that layer is left to the very action of timeman it writes it with, rights
			// and all: routing the write here must not turn into a second implementation of it.
			$this->forward(Controller\FullReport::class, $aiLayerAction, ['reportId' => $reportId]);

			return $this->errorCollection->isEmpty();
		}

		$result = FullReportMark::set($reportId, $mark, (int)$this->getCurrentUser()?->getId());
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return false;
		}

		return true;
	}

	/**
	 * Report sent by the old scheme. The client comes here while the AI reports layer is off: there the send
	 * must reach the legacy row, the livefeed entry and the manager the same way the web path sends it.
	 *
	 * The report id is optional on purpose: the first send of a period has no saved report, and both the web
	 * path and `timeman.V2.FullReport.submit` create the row in that case.
	 *
	 * The base is the marked up text the phone made the plain text of; without it the text is stored as sent.
	 *
	 * @return bool|array{id: int} the Boolean answer or the actual report ID on request
	 * @ajaxAction timemanmobile.FullReport.submit
	 */
	public function submitAction(
		int $reportId = 0,
		string $reportText = '',
		?string $baseReportText = null,
		bool $withReportId = false,
	): bool|array
	{
		$result = FullReportSend::send($reportId, $reportText, $baseReportText);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return false;
		}

		return $withReportId ? ['id' => (int)$result->getData()['id']] : true;
	}

	/**
	 * @ajaxAction timemanmobile.FullReport.submitForPeriod
	 */
	public function submitForPeriodAction(
		#[PositiveNumber]
		int $dateFrom,
		#[PositiveNumber]
		int $dateTo,
		string $reportText = '',
		?string $baseReportText = null,
		int $reportId = 0,
	): ?array
	{
		$userId = FullReportAccess::currentUserId();
		if ($userId <= 0 || !FullReportAccess::isWorktimeToolAvailable())
		{
			$this->addError(new Error('Access denied.', 'ACCESS_DENIED'));

			return null;
		}

		if (!$this->canSubmitForPeriod())
		{
			$this->addError(new Error('Sending a report for a fixed period is unavailable.'));

			return null;
		}

		if ($reportId > 0)
		{
			$pool = Application::getInstance()->getConnectionPool();
			$pool->useMasterOnly(true);
			try
			{
				$report = (new FullReportProvider())->getByIdWithoutParticipants($reportId);
			}
			finally
			{
				$pool->useMasterOnly(false);
			}
			if ($report?->userId !== $userId)
			{
				$this->addError(new Error('Access denied.', 'ACCESS_DENIED'));

				return null;
			}
		}
		else
		{
			$draft = AddCommand::forReportPeriod($userId, $dateFrom, $dateTo)->run();
			if (!$draft->isSuccess())
			{
				$this->addErrors($draft->getErrors());

				return null;
			}

			$reportId = (int)($draft->getData()['id'] ?? 0);
			if ($reportId <= 0)
			{
				$this->addError(new Error('Failed to retrieve draft ID.'));

				return null;
			}
		}

		$expectedPeriod = ['dateFrom' => $dateFrom, 'dateTo' => $dateTo];
		$sent = $this->isAiReportsEnabledFor($userId)
			? (new SendCommand($reportId, $userId, $reportText, $baseReportText, $expectedPeriod))->run()
			: FullReportSend::send($reportId, $reportText, $baseReportText, $expectedPeriod);
		if (!$sent->isSuccess())
		{
			$this->addErrors($sent->getErrors());

			return null;
		}

		return ['id' => (int)$sent->getData()['id']];
	}

	private function canSubmitForPeriod(): bool
	{
		// Installed timeman versions before this change cannot validate the period at write time.
		// @phpstan-ignore function.alreadyNarrowedType
		return Loader::includeModule('timeman') && method_exists(AddCommand::class, 'forReportPeriod');
	}

	/**
	 * The action of the AI reports layer this decision belongs to, and none when it belongs to the old
	 * scheme. A mark the layer cannot write and a report nobody owns both stay with the old scheme: it
	 * answers an unknown mark and a missing report the way the client already reads them, and nothing is
	 * asked about the settings of a user who does not exist.
	 */
	private function aiLayerActionFor(int $reportId, string $mark): ?string
	{
		$action = self::AI_LAYER_MARK_ACTIONS[$mark] ?? null;
		if ($action === null)
		{
			return null;
		}

		$ownerId = FullReportMark::ownerIdOf($reportId);

		return $ownerId > 0 && $this->isAiReportsEnabledFor($ownerId) ? $action : null;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function flattenUserReportsPage(UserReportsPage $page): array
	{
		$items = [];
		/** @var UserReports $userReports */
		foreach ($page->items as $userReports)
		{
			$userId = $userReports->userId;

			$items[] = [
				'id' => 'user-' . $userId,
				'itemType' => self::ITEM_TYPE_USER,
				'userId' => $userId,
				'user' => $userReports->user?->toArray() ?? ['id' => $userId],
			];

			/** @var FullReportDto $report */
			foreach ($userReports->reports as $report)
			{
				$items[] = [
					'id' => 'report-' . $report->id,
					'itemType' => self::ITEM_TYPE_ROW,
					'userId' => $report->userId,
					'report' => $report->toArray(),
				];
			}
		}

		return $items;
	}
}
