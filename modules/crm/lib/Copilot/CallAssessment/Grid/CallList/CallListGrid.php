<?php

namespace Bitrix\Crm\Copilot\CallAssessment\Grid\CallList;

use Bitrix\Crm\Copilot\AiQualityAssessment\Entity\AiQualityAssessmentTable;
use Bitrix\Crm\Copilot\CallAssessment\Grid\CallList\Column\Provider\CallListDataProvider;
use Bitrix\Crm\Copilot\CallAssessment\Grid\CallList\Row\Assembler\CallListRowAssembler;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Grid\Column\Columns;
use Bitrix\Main\Grid\Grid;
use Bitrix\Main\Grid\Pagination\PaginationFactory;
use Bitrix\Main\Grid\Row\Rows;
use Bitrix\Main\Grid\Settings;
use Bitrix\Main\UI\PageNavigation;
use CCrmActivity;

final class CallListGrid extends Grid
{
	private const FIELD_ASSESSMENT = 'ASSESSMENT';

	public function __construct(
		Settings $settings,
		private readonly array $userFilterConditions = [],
	)
	{
		parent::__construct($settings);
	}

	protected function createColumns(): Columns
	{
		return new Columns(new CallListDataProvider());
	}

	protected function createRows(): Rows
	{
		return new Rows(new CallListRowAssembler($this->getVisibleColumnsIds()));
	}

	protected function createPagination(): ?PageNavigation
	{
		return (new PaginationFactory($this, null))->create();
	}

	protected function getDefaultSorting(): array
	{
		return ['ACTIVITY.START_TIME' => 'DESC'];
	}

	public function getOrmFilter(): ?array
	{
		$filter = parent::getOrmFilter() ?? [];

		foreach ($this->userFilterConditions as $key => $value)
		{
			$filter[$key] = $value;
		}

		$filter['=USE_IN_RATING'] = true;
		$filter['=ACTIVITY_TYPE'] = AiQualityAssessmentTable::ACTIVITY_TYPE_CALL;

		$permSql = CCrmActivity::BuildPermSql('A', 'READ', ['RAW_QUERY' => true]);
		if ($permSql === false)
		{
			// User has no access to any activities; force empty result.
			$filter['=ACTIVITY_ID'] = 0;
		}
		elseif ($permSql !== '')
		{
			$filter['@ACTIVITY_ID'] = new SqlExpression($permSql);
		}

		$withoutClosed = $this->conditionOfNoClosedCallsByAssessment();
		if ($withoutClosed !== '')
		{
			$filter[] = ['@ACTIVITY_ID' => new SqlExpression(
				'SELECT A.ID FROM ' . CCrmActivity::TABLE_NAME . ' A WHERE ' . $withoutClosed,
			)];
		}

		return $filter;
	}

	/**
	 * A selection or an order by the assessment would tell, by the rows it picks or by their order, the assessment
	 * of a call closed to the reader, which the row does not show: such a selection leaves the closed calls out, the
	 * way a selection by the content of an activity does ({@see FormActivityConcealment::withoutClosedForms()}).
	 * Empty for any other selection and for a reader nothing is closed to.
	 */
	private function conditionOfNoClosedCallsByAssessment(): string
	{
		$byAssessment = array_filter(
			[...array_keys($this->userFilterConditions), ...array_keys($this->getOrmOrder())],
			static fn ($key): bool => is_string($key)
				&& ltrim($key, '!=<>@%') === self::FIELD_ASSESSMENT,
		);
		if ($byAssessment === [])
		{
			return '';
		}

		$concealment = FormActivityConcealment::forHitReader((int)Container::getInstance()->getContext()->getUserId());

		return $concealment->mayClose() ? $concealment->conditionOfNoClosedContent('A') : '';
	}

	public function getOrmSelect(): array
	{
		return [
			'ID',
			'ACTIVITY_ID',
			'ASSESSMENT',
			'ASSESSMENT_SETTING_ID',
			'RATED_USER_ID',
			'ACTIVITY_SUBJECT' => 'ACTIVITY.SUBJECT',
			'ACTIVITY_START' => 'ACTIVITY.START_TIME',
			'OWNER_TYPE_ID' => 'ACTIVITY.OWNER_TYPE_ID',
			'OWNER_ID' => 'ACTIVITY.OWNER_ID',
			'CALL_THEME' => 'SUMMARY.THEME',
			'ACTIVITY_TYPE_ID' => 'ACTIVITY.TYPE_ID',
			'ACTIVITY_PROVIDER_ID' => 'ACTIVITY.PROVIDER_ID',
			'ACTIVITY_PROVIDER_TYPE_ID' => 'ACTIVITY.PROVIDER_TYPE_ID',
			'ACTIVITY_DIRECTION' => 'ACTIVITY.DIRECTION',
		];
	}

	/**
	 * The rows of the page without the content of a call closed to the reader (the decision of 14.10.2026: a call
	 * of a record whose client is closed is closed as a letter is): the theme of its summary and its subject give
	 * way to the name of its kind, its assessment is not shown, and an owner that is such a client is told as a
	 * hidden client, with no link. The row itself stays.
	 */
	public function setRawRows(iterable $rawValue): void
	{
		$rows = [];
		foreach ($rawValue as $row)
		{
			$rows[] = $row;
		}

		$concealment = FormActivityConcealment::forHitReader(
			(int)Container::getInstance()->getContext()->getUserId(),
		);
		$closedIds = $concealment->mayClose()
			? $concealment->closedContentIdsAmong(array_map(self::activityOf(...), $rows))
			: []
		;
		foreach ($rows as $key => $row)
		{
			$activity = self::activityOf($row);
			if (!isset($closedIds[$activity['ID']]))
			{
				continue;
			}

			$row['CALL_THEME'] = '';
			$row['ACTIVITY_SUBJECT'] = LegacyHistoryGuard::kindOfActivity($activity);
			$row['ASSESSMENT'] = 0;
			$owner = $concealment->withoutOwnerOfClient($activity);
			if ((int)($owner['OWNER_ID'] ?? 0) !== $activity['OWNER_ID'])
			{
				$row['OWNER_TYPE_ID'] = (int)($owner['OWNER_TYPE_ID'] ?? 0);
				$row['OWNER_ID'] = (int)($owner['OWNER_ID'] ?? 0);
				$row['IS_CLIENT_HIDDEN'] = true;
			}
			$rows[$key] = $row;
		}

		parent::setRawRows($rows);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array{ID: int, TYPE_ID: int, PROVIDER_ID: string, PROVIDER_TYPE_ID: string, DIRECTION: int,
	 *     OWNER_TYPE_ID: int, OWNER_ID: int}
	 */
	private static function activityOf(array $row): array
	{
		return [
			'ID' => (int)($row['ACTIVITY_ID'] ?? 0),
			'TYPE_ID' => (int)($row['ACTIVITY_TYPE_ID'] ?? 0),
			'PROVIDER_ID' => (string)($row['ACTIVITY_PROVIDER_ID'] ?? ''),
			'PROVIDER_TYPE_ID' => (string)($row['ACTIVITY_PROVIDER_TYPE_ID'] ?? ''),
			'DIRECTION' => (int)($row['ACTIVITY_DIRECTION'] ?? 0),
			'OWNER_TYPE_ID' => (int)($row['OWNER_TYPE_ID'] ?? 0),
			'OWNER_ID' => (int)($row['OWNER_ID'] ?? 0),
		];
	}
}
