<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\WorkflowTemplate;

use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\PilotVersionRepository;
use Bitrix\Bizproc\Internal\Service\Pilot\CommonRevisionWriter;
use Bitrix\Bizproc\Public\Service\WorkflowTemplate\Dto\PilotEditorState;

/**
 * Everything an editor of templates has to know about the pilot of a template, given as one ready answer.
 * The editor lives in a module of its own, while the snapshot of the pilot and the fingerprint of the
 * common scheme are internals of this one - so they are asked here and nowhere else.
 *
 * The whole state is built in a single pass on purpose: the fields of it stand on questions that overlap,
 * and asking them field by field is what the editor used to pay a query for.
 */
final class PilotEditorStateService
{
	public function __construct(
		private readonly PilotVersionRepository $pilotRepository = new PilotVersionRepository(),
		private readonly CommonRevisionWriter $revisionWriter = new CommonRevisionWriter(),
	)
	{
	}

	/**
	 * @deprecated The pilot publication is always available. Kept for the editors that still ask it.
	 */
	public function isFeatureEnabled(): bool
	{
		return true;
	}

	/**
	 * Whether a pilot acts on the template, and the only question the operations over a live pilot ask
	 * before they act: the snapshot carries the whole executable scheme, and reading it to learn that the
	 * pilot is there is the heaviest way to learn it.
	 */
	public function hasPilot(int $templateId): bool
	{
		return $this->pilotRepository->hasPilot($templateId);
	}

	public function hasCommonVersion(int $templateId): bool
	{
		return $this->revisionWriter->hasCommonVersion($templateId);
	}

	public function markTemplateWithoutCommonVersion(int $templateId): bool
	{
		return $this->revisionWriter->markNoCommonVersion($templateId);
	}

	/**
	 * The freeze of the settings is unfolded here instead of being asked of the gate that guards the write
	 * of them: its condition is the two questions this method has just answered, and the gate would ask
	 * both of them a second time - the snapshot with its whole scheme included.
	 */
	public function getEditorState(int $templateId): PilotEditorState
	{
		$pilot = $this->pilotRepository->getByTemplateId($templateId);
		$hasCommonVersion = $this->hasCommonVersion($templateId);

		return new PilotEditorState(
			hasPilot: $pilot !== null,
			pilotId: $pilot?->id,
			publishedBy: $pilot?->createdBy,
			publishedAt: $pilot?->created,
			audienceCount: $pilot !== null ? count($pilot->accessCodes) : null,
			hasCommonVersion: $hasCommonVersion,
			settingsFrozen: $pilot !== null && $hasCommonVersion,
			executableFields: $pilot?->executableFields,
		);
	}
}
