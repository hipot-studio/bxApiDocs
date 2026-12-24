<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\WorkflowTemplate;

use Bitrix\Bizproc\Internal\Entity\WorkflowTemplate\AudienceMatch;
use Bitrix\Bizproc\Internal\Entity\WorkflowTemplate\PilotAudienceCheck;
use Bitrix\Bizproc\Internal\Entity\WorkflowTemplate\VersionChoice;
use Bitrix\Bizproc\Internal\Exception\Pilot\AudienceUnavailableException;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\PilotVersionRepository;
use Bitrix\Bizproc\Internal\Service\Pilot\PilotAudienceService;
use Bitrix\Bizproc\Internal\Service\Pilot\PilotDiagnostics;
use Bitrix\Bizproc\Internal\Service\Pilot\PilotPresence;
use Bitrix\Bizproc\Internal\Service\Pilot\PilotTemplateSettings;
use Bitrix\Bizproc\Starter\Enum\ManualStartSurface;
use Bitrix\Main\Diag\LoggerFactory;
use Psr\Log\LoggerInterface;

/**
 * The single answer to "which version of this template acts for this employee at this start". Neither a
 * start surface nor a start form chooses a version of its own: they only mark the start as a manual one
 * and name the initiator, and the answer is given here.
 *
 * Two kinds of callers ask it. The runtime asks before loading the scheme, and the preparation of the
 * start form asks before the run exists at all - the set of the parameters shown has to belong to the
 * version that will be started.
 *
 * The safe default of every branch is the common version. A start that could not be attributed to a
 * manual start of an employee runs the common scheme, and for that employee it is an ordinary start and
 * not an error. The same holds for a refusal of the audience service:
 * a platform that cannot answer must not fail a start.
 *
 * Until the portal has a pilot the audience rule costs nothing: the presence of a pilot is a cached
 * portal-wide answer, and the common revision is not read either - a start nobody asked the audience
 * about has nothing to keep it for.
 */
class PilotVersionResolver
{
	private const LOGGER_ID = 'bizproc.pilot';

	public function __construct(
		private readonly PilotVersionRepository $pilotRepository = new PilotVersionRepository(),
		private readonly PilotAudienceService $audienceService = new PilotAudienceService(),
		private readonly PilotPresence $presence = new PilotPresence(),
		private readonly PilotTemplateSettings $settings = new PilotTemplateSettings(),
		private readonly PilotDiagnostics $diagnostics = new PilotDiagnostics(),
	)
	{
	}

	/**
	 * @param string|null $surface the mark of a manual start, null when the start carries none
	 * @param bool $isNonManualStart a start that is known not to be a manual one - a child process of the
	 *     "Start a workflow" step, a debug run, a confirmed automatic start. Such a start asks no question
	 *     about the version and is no case for the diagnostics either: there is nothing to mark
	 *. names this branch isChildOrDebug.
	 * @param string|null $workflowId the run the start belongs to; the diagnostics is the only consumer,
	 *     and the preparation of a start form has no run to name
	 */
	public function resolve(
		int $templateId,
		int $initiatorId,
		?string $surface = null,
		bool $isNonManualStart = false,
		?string $workflowId = null,
	): VersionChoice
	{
		$surface = $this->markOf($surface);

		if ($isNonManualStart || !$this->presence->hasAnyPilot())
		{
			return $this->commonChoice($templateId, null, $surface);
		}

		if ($surface === null || $initiatorId <= 0)
		{
			$this->diagnostics->registerUnmarkedStart($templateId, $surface, $workflowId, max($initiatorId, 0));

			return $this->commonChoice($templateId, null, $surface);
		}

		$membership = $this->findMembership($initiatorId, $templateId);
		if ($membership['check'] !== PilotAudienceCheck::Matched)
		{
			return $this->commonChoice($templateId, $membership['check'], $surface);
		}

		$pilot = $this->pilotRepository->getRuntimeVersion($templateId, $membership['pilotId']);
		if ($pilot === null)
		{
			// the pilot was stopped between the membership query and the snapshot read
			return $this->commonChoice($templateId, null, $surface);
		}

		return VersionChoice::pilotRuntime(
			$templateId,
			$pilot['executableFields'],
			$pilot['revision'],
			$surface,
		);
	}

	/**
	 * List projection of selected pilots. Common/absent choices need no scheme or common revision.
	 * Each bounded batch costs one membership query and one snapshot query, independent of density.
	 * @return array<int, VersionChoice>
	 */
	public function resolveBatch(array $templateIds, int $initiatorId, ?string $surface): array
	{
		$surface = $this->markOf($surface);
		if (!$templateIds || $initiatorId <= 0 || $surface === null || !$this->presence->hasAnyPilot())
		{
			return [];
		}
		try
		{
			$matched = $this->audienceService->matchTemplatePilotIds($initiatorId, $templateIds);
		}
		catch (AudienceUnavailableException $exception)
		{
			$this->logAudienceRefusal(0, $exception);

			return [];
		}
		$result = [];
		foreach ($this->pilotRepository->getRuntimeVersions($matched) as $templateId => $pilot)
		{
			$result[$templateId] = VersionChoice::pilotRuntime(
				$templateId, $pilot['executableFields'], $pilot['revision'], $surface,
			);
		}

		return $result;
	}

	/**
	 * What the audience answered, as the record the diagnostics keeps. A refusal of the service is an
	 * answer of its own and not "did not belong": counting it as one would raise the denominator of the
	 * coverage metric with starts nobody ever checked. The start itself goes on over the common version -
	 * a platform that did not answer must not fail it.
	 *
	 * A template with no pilot version of its own was never a case for the audience, so the question
	 * counts as unasked and the check is null.
	 *
	 * @return array{check: ?PilotAudienceCheck, pilotId: int|null}
	 */
	private function findMembership(int $initiatorId, int $templateId): array
	{
		try
		{
			$membership = $this->audienceService->classifyTemplateWithPilotId($initiatorId, $templateId);

			return ['check' => self::checkOf($membership['match']), 'pilotId' => $membership['pilotId']];
		}
		catch (AudienceUnavailableException $exception)
		{
			$this->logAudienceRefusal($templateId, $exception);

			return ['check' => PilotAudienceCheck::Unavailable, 'pilotId' => null];
		}
	}

	private static function checkOf(AudienceMatch $match): ?PilotAudienceCheck
	{
		return match ($match)
		{
			AudienceMatch::Matched => PilotAudienceCheck::Matched,
			AudienceMatch::NotMatched => PilotAudienceCheck::NotMatched,
			AudienceMatch::NotApplicable => null,
		};
	}

	/**
	 * The revision is read where it is going to be kept: a start that asked the audience about is the one
	 * the diagnostics has something to mark, and every other branch leaves the revision empty instead of
	 * paying a query for a value nobody stores. This is the query the ordinary start of a portal stopped
	 * paying.
	 */
	private function commonChoice(
		int $templateId,
		?PilotAudienceCheck $check,
		?string $surface,
	): VersionChoice
	{
		$revision = $check === null ? '' : $this->commonRevisionOf($templateId);

		return VersionChoice::common($check, $revision, $surface);
	}

	/**
	 * A stored value is taken as it is, an empty one included, and the lazy fill of a template written
	 * before the feature is not triggered here: it hashes the whole activity tree, which is the cost of
	 * the start itself.
	 */
	private function commonRevisionOf(int $templateId): string
	{
		return $this->settings->getCommonSchemeRevision($templateId) ?? '';
	}

	/**
	 * A mark outside the register is no mark at all. The value taken here reaches the column of the
	 * diagnostics and the report of the console, and a surface naming itself with a literal of its own
	 * would be counted as a group nobody can find in {@see ManualStartSurface} - and printed into a
	 * terminal that reads the formatting of what it prints.
	 */
	private function markOf(?string $surface): ?string
	{
		return ManualStartSurface::tryFrom(trim((string)$surface))?->value;
	}

	private function logAudienceRefusal(int $templateId, \Throwable $exception): void
	{
		$this->getLogger()?->warning(
			'Bizproc pilot audience is unavailable for template {templateId}: {message}',
			[
				'templateId' => $templateId,
				'message' => $exception->getMessage(),
			],
		);
	}

	/**
	 * Null while the logger is switched off in the registry: there is nothing to write the diagnostics
	 * to, so the caller skips it instead of feeding a NullLogger.
	 */
	private function getLogger(): ?LoggerInterface
	{
		return (new LoggerFactory(alwaysReturnLogger: false))->createById(self::LOGGER_ID);
	}
}
