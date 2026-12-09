<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Pilot;

use Bitrix\Bizproc\Internal\Entity\WorkflowTemplate\PilotAudienceCheck;
use Bitrix\Bizproc\Internal\Model\Pilot\WorkflowPilotGapTable;
use Bitrix\Bizproc\Internal\Model\Pilot\WorkflowPilotStateTable;
use Bitrix\Bizproc\Internal\Service\StartStat\PortalDate;
use Bitrix\Bizproc\Starter\Enum\ManualStartSurface;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlHelper;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * How far the pilot coverage of a period diverged from what it was meant to be. A divergence is one case
 * and one case only: the audience of a pilot answered "belongs" and the employee ran the common scheme
 * all the same. A refusal of the audience service is counted apart - the start went on, but which
 * version it was entitled to nobody knows - and a start the audience was never asked about is no case at
 * all and never enters the denominator.
 *
 * The whole period costs two queries and keeps costing two: the counts are aggregated by the database
 * and the identifiers of the instances stay there. A reader that brought them into PHP to filter the
 * orphans out would pay for a period with the number of the starts it holds; here the orphans are cut by
 * the join with the state, which is also the only thing that makes a row without a state invisible.
 *
 * An answer of this reader is never just a number. A period whose data are known to be partial - the
 * storage was not declared ready yet, or a day of it lost the marks of at least one start - comes back
 * incomplete and names why, because a clean zero and an unwritten zero look exactly alike.
 *
 * The count of the divergences is a detector of a regression and not a measurement of the coverage. The
 * choice of the version leaves no other way to produce one: "belongs" travels with the pilot branch alone
 * ({@see \Bitrix\Bizproc\Internal\Entity\WorkflowTemplate\VersionChoice::pilotRuntime()}), and the single
 * branch where a member of the audience ends up on the common scheme - the pilot stopped between the
 * check and the read of the snapshot - records nothing at all (AC-027). A number above zero therefore
 * says the choice of the version went wrong; a zero says nothing about how far the pilot reached, and
 * that question is answered by the checked starts and their surfaces.
 */
class PilotDivergenceReader
{
	public const ERROR_CODE = 'BIZPROC_PILOT_DIVERGENCE_UNREAD';

	/** The period begins before the portal was known to store the marks at all. */
	public const REASON_BEFORE_DIAGNOSTICS_START = 'before_diagnostics_start';

	/** At least one day of the period is known to have lost the marks of a start. */
	public const REASON_WRITE_FAILURE_DAY = 'write_failure_day';

	/**
	 * What the caller is told about a read the base refused. The details of the refusal - the fragment of
	 * the query, the names of the tables and of the columns - belong to the journal of the portal and not
	 * to an Error: the Error is public, and the next consumer of it may well be an answer of the web.
	 */
	private const UNREADABLE_MESSAGE = 'Bizproc: the divergences of the pilot coverage are unreadable';

	private const LOGGER_ID = 'bizproc.pilot';

	private const STATE_JOIN = 'LIVE_STATE';
	private const CHECKED_ALIAS = 'CHECKED_STARTS';
	private const DIVERGENT_ALIAS = 'DIVERGENT_STARTS';
	private const UNAVAILABLE_ALIAS = 'UNAVAILABLE_CHECKS';

	/**
	 * @param DateTime $from the first moment of the period, included
	 * @param DateTime $to the first moment after the period, excluded
	 *
	 * @return Result Data of a successful read is [
	 *     'divergentStarts' => int, 'checkedStarts' => int, 'unavailableChecks' => int,
	 *     'surfaces' => array<string, int>, 'complete' => bool, 'incompleteReasons' => string[],
	 * ]
	 */
	public function read(DateTime $from, DateTime $to): Result
	{
		$result = new Result();

		// A portal the code reached ahead of the schema has no storage of the marks at all, and a question
		// asked of a table that is not there comes back as a refusal of the base - the legitimate zero of
		// such a portal would turn into an error of the read. The answer is known without any query.
		if (!PilotDiagnosticsReadiness::isReady())
		{
			return $result->setData(self::reportOfAnUnreadyPortal());
		}

		try
		{
			$rows = $this->aggregate($from, $to);
			$reasons = $this->incompleteReasons($from, $to);
		}
		catch (Throwable $error)
		{
			$this->logRefusal($from, $to, $error);

			return $result->addError(new Error(self::UNREADABLE_MESSAGE, self::ERROR_CODE));
		}

		$divergentStarts = 0;
		$checkedStarts = 0;
		$unavailableChecks = 0;
		$surfaces = self::zeroSurfaces();

		foreach ($rows as $row)
		{
			$surface = (string)$row['SURFACE'];
			$starts = (int)$row[self::CHECKED_ALIAS];

			$divergentStarts += (int)$row[self::DIVERGENT_ALIAS];
			$checkedStarts += $starts;
			$unavailableChecks += (int)$row[self::UNAVAILABLE_ALIAS];
			$surfaces[$surface] = ($surfaces[$surface] ?? 0) + $starts;
		}

		return $result->setData([
			'divergentStarts' => $divergentStarts,
			'checkedStarts' => $checkedStarts,
			'unavailableChecks' => $unavailableChecks,
			'surfaces' => $surfaces,
			'complete' => $reasons === [],
			'incompleteReasons' => $reasons,
		]);
	}

	/**
	 * The same read asked in the calendar days of the portal, both of them included. Which moments such a
	 * period is bounded by is answered by {@see PortalDayRange} alone, so a consumer holding days never
	 * assembles the boundaries itself.
	 *
	 * @return Result the data of a successful read are the data of {@see self::read()}
	 */
	public function readDays(PortalDayRange $days): Result
	{
		return $this->read($days->from(), $days->until());
	}

	/**
	 * What a portal never known to store the marks answers about any period: no starts on any surface, and
	 * the whole period uncovered for the very reason the full read would name here - the diagnostics of
	 * this portal have not begun.
	 *
	 * @return array<string, mixed> the data of {@see self::read()}
	 */
	private static function reportOfAnUnreadyPortal(): array
	{
		return [
			'divergentStarts' => 0,
			'checkedStarts' => 0,
			'unavailableChecks' => 0,
			'surfaces' => self::zeroSurfaces(),
			'complete' => false,
			'incompleteReasons' => [self::REASON_BEFORE_DIAGNOSTICS_START],
		];
	}

	/**
	 * One aggregating query of the whole period. The join is inner and the counts are taken from the
	 * state side, so a row whose state is gone is counted nowhere; nothing but the counts and the surface
	 * of a group leaves the database.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	protected function aggregate(DateTime $from, DateTime $to): array
	{
		$helper = Application::getConnection()->getSqlHelper();

		return WorkflowPilotStateTable::query()
			->registerRuntimeField(
				self::STATE_JOIN,
				new Reference(
					self::STATE_JOIN,
					WorkflowStateTable::class,
					Join::on('this.WORKFLOW_ID', 'ref.ID'),
					['join_type' => Join::TYPE_INNER],
				),
			)
			->registerRuntimeField(self::divergentField($helper))
			->registerRuntimeField(self::unavailableField($helper))
			->setSelect(['SURFACE', self::DIVERGENT_ALIAS, self::UNAVAILABLE_ALIAS])
			->addSelect(Query::expr(self::CHECKED_ALIAS)->count(self::STATE_JOIN . '.ID'))
			->where('STARTED_AT', '>=', $from)
			->where('STARTED_AT', '<', $to)
			->setGroup(['SURFACE'])
			->fetchAll()
		;
	}

	/**
	 * A day is incomplete as a whole, so a period touching any part of such a day is incomplete too. The
	 * days are the days of the portal, the same ones the writer stores.
	 */
	private function hasFailureDay(DateTime $from, DateTime $to): bool
	{
		$lastMoment = DateTime::createFromTimestamp(max($from->getTimestamp(), $to->getTimestamp() - 1));

		return WorkflowPilotGapTable::getCount([
			'>=FAILURE_DAY' => PortalDate::of($from),
			'<=FAILURE_DAY' => PortalDate::of($lastMoment),
		]) > 0;
	}

	/**
	 * @return string[]
	 */
	private function incompleteReasons(DateTime $from, DateTime $to): array
	{
		$reasons = [];

		if (!$this->startsAfterTheDiagnostics($from))
		{
			$reasons[] = self::REASON_BEFORE_DIAGNOSTICS_START;
		}

		if ($this->hasFailureDay($from, $to))
		{
			$reasons[] = self::REASON_WRITE_FAILURE_DAY;
		}

		return $reasons;
	}

	/**
	 * An empty option is the answer "the portal was never known to store the marks", and then no part of
	 * the period is covered: the writer of such a portal stores nothing and leaves no day of a failure
	 * behind either.
	 */
	private function startsAfterTheDiagnostics(DateTime $from): bool
	{
		$start = PilotDiagnosticsReadiness::since();

		return $start !== null && $from->getTimestamp() >= $start->getTimestamp();
	}

	private static function divergentField(SqlHelper $helper): ExpressionField
	{
		$matched = static::literalOf($helper, PilotAudienceCheck::Matched->value);

		return new ExpressionField(
			self::DIVERGENT_ALIAS,
			"SUM(CASE WHEN %s = {$matched} AND %s = 'N' THEN 1 ELSE 0 END)",
			['PILOT_AUDIENCE_MATCH', 'IS_PILOT_SCHEME'],
			['data_type' => 'integer'],
		);
	}

	private static function unavailableField(SqlHelper $helper): ExpressionField
	{
		$unavailable = static::literalOf($helper, PilotAudienceCheck::Unavailable->value);

		return new ExpressionField(
			self::UNAVAILABLE_ALIAS,
			"SUM(CASE WHEN %s = {$unavailable} THEN 1 ELSE 0 END)",
			['PILOT_AUDIENCE_MATCH'],
			['data_type' => 'integer'],
		);
	}

	/**
	 * A value turned into a literal of the template of an {@see ExpressionField}. The quotes and the
	 * escaping belong to the helper of the base, so a value carrying a quote or a backslash stays one
	 * value; the per cent is doubled because the template is filled by sprintf, and a single one would
	 * eat the placeholder of the column standing next to it.
	 */
	protected static function literalOf(SqlHelper $helper, string $value): string
	{
		return str_replace('%', '%%', $helper->convertToDbString($value));
	}

	/**
	 * The refusal of the base is written where the rest of the pilot diagnostics is written, and the whole
	 * message of it goes there: a journal of the portal is exactly the place such a fragment belongs to.
	 *
	 * The journal is reached at the very moment the base has just refused, and reaching it costs a read of
	 * its own - the switch of the journal is an option, and an option missing from the cache goes to that
	 * same base. A refusal of that read stays here: an exception leaving the catch would take read() past
	 * its Result, and the caller would get the text of the base instead of the refusal it reports.
	 */
	private function logRefusal(DateTime $from, DateTime $to, Throwable $error): void
	{
		try
		{
			$this->getLogger()?->error(
				'Bizproc: the divergences of the pilot coverage are unreadable: {message}',
				[
					'from' => $from->format('Y-m-d H:i:s'),
					'to' => $to->format('Y-m-d H:i:s'),
					'message' => $error->getMessage(),
				],
			);
		}
		catch (Throwable)
		{
			// the last line of the containment: a read already refused is not failed again by its journal
		}
	}

	/**
	 * Null while the logger is switched off in the registry: there is nothing to write the details to,
	 * so the caller skips them instead of feeding a NullLogger.
	 */
	protected function getLogger(): ?LoggerInterface
	{
		return (new LoggerFactory(alwaysReturnLogger: false))->createById(self::LOGGER_ID);
	}

	/**
	 * A surface nobody started a process from is a zero of the report and not a missing line: the whole
	 * register is answered for, and a surface the database never named is answered for with zero.
	 *
	 * @return array<string, int>
	 */
	private static function zeroSurfaces(): array
	{
		$surfaces = [];
		foreach (ManualStartSurface::cases() as $surface)
		{
			$surfaces[$surface->value] = 0;
		}

		return $surfaces;
	}
}
