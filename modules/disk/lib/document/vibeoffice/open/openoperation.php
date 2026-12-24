<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Vibeoffice\OpeningBudget;

final class OpenOperation
{
	/**
	 * A signed stage is resumed only after validating its session against the current entry.
	 * A missing or stale stage returns null. New admissions return a session or a refusal.
	 * @param \Closure(string,string,?int,OpeningBudget,bool,?string,bool,?int,bool):
	 * 	(DocumentSession|OpenSignal|StageReadmission|ReplacementAdmission|null) $admit
	 * @param \Closure(DocumentSession,string,?string,?string,OpeningBudget):OpenAttempt $open
	 * @param \Closure(DocumentSession,OpeningBudget,\Bitrix\Disk\Document\Vibeoffice\OpeningOperation):void $synchronize
	 * @param \Closure(OpenDecision,string):string $renderStub
	 * @param \Closure(DocumentSession,string,OpenSignal,OpeningBudget,?string):bool $releaseRefusal
	 * @param \Closure(DocumentSession,string,OpenSignal,OpeningBudget):?OpenSignal $recoverSave
	 * @param \Closure(DocumentSession,DocumentSession,string,OpeningBudget):?OpenSignal|null $keepDisplayedView
	 * Fresh admission must skip the request's existing session. A successful release permits leaving
	 * the stage, including when a previous outstanding send retains its original carrier.
	 * A recovery signal confirms a durable marker for this reservation. Null preserves its identity.
	 */
	public function __construct(
		private readonly \Closure $admit,
		private readonly \Closure $open,
		private readonly \Closure $synchronize,
		private readonly \Closure $renderStub,
		private readonly int $callBudgetMs,
		private readonly \Closure $releaseRefusal,
		private readonly \Closure $recoverSave,
		private readonly ?\Closure $keepDisplayedView = null,
	)
	{
	}

	public function run(OpenRequest $request): OpenAnswer
	{
		$token = $request->token;
		if ($request->entryRefusal !== null)
		{
			return $this->stub($this->decision($request->entryRefusal), $token);
		}
		if ($request->cause === OpenCause::StartEdit && $request->currentView === null)
		{
			return $this->stub($this->decision(OpenReason::AccessDenied), $token);
		}
		if ($request->cause->isEditorUnavailable($request->endedCause))
		{
			return $this->stub($this->decision(OpenReason::EditorUnavailable), $token);
		}
		if ($request->readinessRefusal !== null)
		{
			return $this->finish($request, $this->decision($request->readinessRefusal), $token);
		}

		$stage = $token->stage();
		$fused = $token->operation()->isExhausted();
		if ($fused && $request->cause === OpenCause::StartEdit)
		{
			return $this->finish($request, $this->decision(OpenReason::WaitFuse), $token);
		}
		if ($stage !== null && (!$fused || $stage['mode'] === 'view'))
		{
			$budget = $this->budget($token, $stage['mode']);
			$reason = $stage['mode'] === 'view'
				? ($fused ? OpenReason::WaitFuse : ($stage['viewReason'] ?? $request->viewReason ?? OpenReason::ViewRequested))
				: null;
			if ($token->needsReadmission())
			{
				return $this->admitAndSend($request, $token, $stage['key'], $reason, $fused, $budget);
			}
			$session = ($this->admit)(
				$stage['mode'], $stage['key'], $stage['sessionId'], $budget,
				false, $stage['hostOpenId'], $token->usedReplacement(), null, false,
			);
			if ($session instanceof StageReadmission)
			{
				$replace = $session === StageReadmission::Replacement && !$token->usedReplacement();
				return $this->admitAndSend($request, $token->readmitStage($replace), $stage['key'], $reason, $fused, $budget);
			}
			if ($session instanceof OpenSignal)
			{
				return $this->refusal($request, $token, OpenReasonTable::classify($session, $stage['mode'] === 'edit'), $fused);
			}
			if ($session instanceof DocumentSession && (int)$session->getId() === $stage['sessionId']
				&& $session->isEdit() === ($stage['mode'] === 'edit'))
			{
				return $this->send(
					$request, $token, $session, $stage['key'], $budget, $stage['hostOpenId'],
					$reason, $fused,
				);
			}
			$token = $token->withoutStage();
		}

		$viewReason = match (true)
		{
			$fused => OpenReason::WaitFuse,
			$request->cause === OpenCause::ReopenLoop => OpenReason::ReopenLoop,
			$request->viewReason !== null => $request->viewReason,
			$request->cause === OpenCause::EditorLoadFailed => OpenReason::EditorUnavailable,
			$request->requestedMode === 'view' => OpenReason::ViewRequested,
			default => null,
		};

		return $this->admitAndSend($request, $token->withoutStage(), 'edit', $viewReason, $fused);
	}

	private function admitAndSend(
		OpenRequest $request,
		OpenOperationToken $token,
		string $key,
		?OpenReason $viewReason,
		bool $fused,
		?OpeningBudget $budget = null,
		bool $fromReleasedEdit = false,
	): OpenAnswer
	{
		$mode = $viewReason === null ? 'edit' : 'view';
		if ($mode === 'view' && $request->cause === OpenCause::StartEdit)
		{
			return $this->finish($request, $this->viewDecision($viewReason), $token);
		}
		$budget ??= $this->budget($token, $mode);
		if ($budget->remainingMs() <= 0)
		{
			return $this->refusal($request, $token, $this->decision(OpenReason::LockTimeout), $fused);
		}
		$fresh = $token->needsReadmission();
		$previous = $fresh ? $token->stage() : null;
		$session = ($this->admit)(
			$mode, $key, null, $budget, $fresh,
			$previous['hostOpenId'] ?? null, $token->usedReplacement() && ($previous['mode'] ?? $mode) === $mode,
			$previous['sessionId'] ?? null, $fromReleasedEdit,
		);
		if ($session instanceof ReplacementAdmission)
		{
			if (!$token->usedReplacement())
			{
				$token = $token->readmitStage(replace: true);
			}
			$replacement = $session;
			$session = $replacement->session;
			if ($replacement->refusal !== null)
			{
				$token = $token->withPlatformResponse()->withStage(
					'edit', $key, (int)$session->getId(), $replacement->refusal['openId'], $viewReason,
				);

				return $this->afterRefusal(
					$request, $token, $session, $key, $viewReason, $fused,
					OpenSignal::host($replacement->refusal['reason']), $budget, releasedReplacement: true,
				);
			}
		}
		if (!$session instanceof DocumentSession)
		{
			$decision = OpenReasonTable::classify($session ?? OpenSignal::host(OpenReason::FileMissing), $mode === 'edit');
			if ($decision->outcome === OpenOutcome::View && $mode === 'edit')
			{
				return $this->admitAndSend($request, $token, 'edit', $decision->reason, $fused);
			}
			return $this->refusal($request, $token, $decision, $fused);
		}
		if ($token->needsReadmission() && (int)$session->getId() === $token->stage()['sessionId'])
		{
			return $this->refusal($request, $token, $this->decision(OpenReason::RegistryBusy), $fused);
		}
		if ($mode === 'edit' && $session->isView())
		{
			$viewReason = OpenReason::EditNotAllowed;
			if ($request->cause === OpenCause::StartEdit)
			{
				return $this->finish($request, $this->decision($viewReason), $token);
			}
			$budget = $this->budget($token, 'view');
		}
		if ($mode === 'view' && !$session->isView())
		{
			return $this->stub($this->decision(OpenReason::AccessDenied), $token);
		}
		return $this->send($request, $token, $session, $key, $budget, null, $viewReason, $fused);
	}

	private function send(
		OpenRequest $request,
		OpenOperationToken $token,
		DocumentSession $session,
		string $key,
		OpeningBudget $budget,
		?string $expectedId,
		?OpenReason $viewReason,
		bool $fused,
	): OpenAnswer
	{
		$attempt = ($this->open)($session, $key, $expectedId, $request->endedKey($key), $budget);
		if ($attempt->platformResponded)
		{
			$token = $token->withPlatformResponse();
		}
		$id = $attempt->hostOpenId ?? $attempt->endedReservationId;
		if ($id !== null
			&& (($expectedId !== null && $id !== $expectedId)
				|| ($token->needsReadmission() && $id === $token->stage()['hostOpenId'])))
		{
			throw new \LogicException('Registered open sent an unexpected reservation.');
		}
		if ($attempt->openConfig !== null)
		{
			return $viewReason === null
				? OpenAnswer::ready($attempt->openConfig, $session, $token, $attempt->editorOptions)
				: OpenAnswer::view($attempt->openConfig, $session, $this->viewDecision($viewReason, $request->cause), $token, $attempt->editorOptions);
		}
		$signal = $attempt->signal;
		$releasedReplacement = false;
		if ($id !== null)
		{
			$token = $token->withStage($session->isEdit() ? 'edit' : 'view', $key, (int)$session->getId(), $id, $viewReason);
			$pair = [$signal->httpStatus, $signal->platformCode];
			if ($signal->hostReason === OpenReason::OriginalGenerationRetired)
			{
				$token = $token->readmitStage();
			}
			elseif ($attempt->endedReservationId !== null)
			{
				if ($signal->hostReason === OpenReason::SourceChanged)
				{
					// A replay recognizes the durable refusal and uses the same successor admission.
					return $this->admitAndSend($request, $token->readmitStage(), $key, $viewReason, $fused, $budget);
				}
				if (!$token->usedReplacement())
				{
					return $this->admitAndSend(
						$request, $token->readmitStage(replace: true), $key, $viewReason, $fused, $budget,
					);
				}
				$releasedReplacement = $signal->responseVerified
					&& RecoverySuccessor::isReplacement($session->getExternalHash());
			}
			elseif ($session->isEdit() && in_array($pair, [[409, 'save_refused'], [410, 'document_key_retired']], true))
			{
				$recovery = $this->recover($session, $id, $signal, $budget);
				if ($recovery !== null)
				{
					$signal = $recovery;
					$token = $token->readmitStage();
				}
			}
			// A refused reader must leave the editing key before opening the overflow view.
			elseif ($this->mayReplace($signal) || ($session->isEdit() && $this->needsRelease($signal))
				|| ($session->isView() && $key === 'edit' && $signal->httpStatus === 409
					&& in_array($signal->platformCode, ['doc_full', 'save_refused', 'saving_in_progress'], true)))
			{
				$replace = $this->mayReplace($signal) && !$token->usedReplacement();
				if (!$this->release($session, $id, $signal, $budget, $replace ? $key : null))
				{
					$decision = OpenReasonTable::classify($signal, $session->isEdit());
					if ($decision->stubKind === StubKind::NoAccess)
					{
						return $this->finish($request, $decision, $token);
					}
					return $this->refusal($request, $token, $this->decision(OpenReason::RegistryBusy), $fused);
				}
				if ($replace)
				{
					return $this->admitAndSend(
						$request, $token->readmitStage(replace: true), $key, $viewReason, $fused, $budget,
					);
				}
				$releasedReplacement = $signal->responseVerified
					&& RecoverySuccessor::isReplacement($session->getExternalHash());
			}
		}
		return $this->afterRefusal(
			$request, $token, $session, $key, $viewReason, $fused, $signal, $budget, $releasedReplacement,
		);
	}

	private function afterRefusal(
		OpenRequest $request,
		OpenOperationToken $token,
		DocumentSession $session,
		string $key,
		?OpenReason $viewReason,
		bool $fused,
		OpenSignal $signal,
		OpeningBudget $budget,
		bool $releasedReplacement,
	): OpenAnswer
	{
		$decision = OpenReasonTable::classify($signal, $session->isEdit(), $key === 'overflow');
		// A pinned version has a single viewing room. Its capacity refusal is final.
		if ($session->isVersion() && $decision->reason === OpenReason::DocFull)
		{
			return $this->finish($request, new OpenDecision(
				OpenOutcome::Stub, OpenReason::DocFull, StubKind::DocumentFull, defect: $fused ? OpenDefect::WaitFuse : null,
			), $token);
		}
		$needsOverflow = in_array($decision->reason, [
			OpenReason::DocFull, OpenReason::SaveRecoveryPending, OpenReason::SavingInProgress,
		], true);
		if ($fused && $session->isView() && $signal->httpStatus !== null && ($key === 'overflow' || !$needsOverflow))
		{
			return $this->finish($request, OpenReasonTable::classifyFinalViewRefusal($signal, $decision), $token);
		}
		if ($decision->outcome === OpenOutcome::Wait)
		{
			return $this->refusal($request, $token, $decision, $fused);
		}
		if ($request->cause === OpenCause::StartEdit || $decision->outcome === OpenOutcome::Stub)
		{
			if ($releasedReplacement && $request->currentView !== null && $decision->stubKind !== StubKind::NoAccess
				&& $request->cause === OpenCause::StartEdit && $this->keepDisplayedView !== null)
			{
				$signal = ($this->keepDisplayedView)(
					$request->currentView, $session, $token->stage()['hostOpenId'], $budget,
				);
				if ($signal !== null)
				{
					return $this->refusal($request, $token, OpenReasonTable::classify($signal, true), $fused);
				}
			}

			return $this->finish($request, $decision, $token);
		}
		if ($key === 'overflow' || ($session->isView() && !$needsOverflow))
		{
			return $this->stub(new OpenDecision(
				OpenOutcome::Stub, OpenReason::EditorUnavailable, StubKind::Outage, defect: $decision->defect,
			), $token);
		}
		if ($decision->reason === OpenReason::DocFull && !$token->operation()->isExhausted())
		{
			($this->synchronize)($session, $this->budget($token, 'view')->limitedTo($token->operation()->remainingMs()), $token->operation());
		}
		$token = $releasedReplacement ? $token->readmitStage() : $token->withoutStage();

		return $this->admitAndSend(
			$request, $token, $needsOverflow ? 'overflow' : 'edit',
			$viewReason === null || $viewReason === OpenReason::ViewRequested ? $decision->reason : $viewReason,
			$fused,
			fromReleasedEdit: $releasedReplacement && $session->isEdit(),
		);
	}

	private function recover(DocumentSession $session, string $id, OpenSignal $signal, OpeningBudget $budget): ?OpenSignal
	{
		try
		{
			return $budget->remainingMs() > 0 ? ($this->recoverSave)($session, $id, $signal, $budget) : null;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function release(DocumentSession $session, string $id, OpenSignal $signal, OpeningBudget $budget, ?string $replacementKey): bool
	{
		try
		{
			return $budget->remainingMs() > 0 && ($this->releaseRefusal)($session, $id, $signal, $budget, $replacementKey);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	private function mayReplace(OpenSignal $signal): bool
	{
		return match ([$signal->httpStatus, $signal->platformCode])
		{
			[410, 'open_operation_sealed'], [409, 'open_operation_recovery_required'] => true,
			default => false,
		};
	}

	private function needsRelease(OpenSignal $signal): bool
	{
		return match ([$signal->httpStatus, $signal->platformCode])
		{
			[503, 'no_capacity'], [409, 'doc_full'], [403, 'no_grant'], [413, 'file_too_large'],
			[422, 'filetype_not_editable'], [422, 'unsupported_filetype'], [423, 'new_sessions_disabled'] => true,
			default => $signal->responseVerified && in_array(OpenReasonTable::classify($signal, true)->reason, [
				OpenReason::UnclassifiedRefusal, OpenReason::PlatformAuth, OpenReason::AccessDenied,
			], true),
		};
	}

	private function refusal(OpenRequest $request, OpenOperationToken $token, OpenDecision $decision, bool $fused): OpenAnswer
	{
		if ($decision->outcome !== OpenOutcome::Wait)
		{
			return $this->finish($request, $decision, $token);
		}
		if ($fused)
		{
			// A local wait can follow lost responses just before the final view probe.
			$unreachable = $decision->reason === OpenReason::ResponseLost
				&& ($token->hasNoPlatformResponse() || $token->lastWaitReason() === OpenReason::ResponseLost);
			return $this->finish($request, new OpenDecision(
				OpenOutcome::Stub, $unreachable ? OpenReason::PlatformUnreachable : OpenReason::EditorUnavailable,
				StubKind::Outage, $unreachable ? null : OpenDefect::WaitFuse,
			), $token);
		}
		if ($token->operation()->isExhausted() && ($token->stage()['mode'] ?? null) !== 'view')
		{
			return $this->run(new OpenRequest(
				$token->withWait($decision->reason), $request->requestedMode, $request->cause,
				$request->endedCause, $request->endedEditorKey, $request->currentView, viewReason: $request->viewReason,
			));
		}
		return OpenAnswer::wait($decision, $token);
	}

	private function finish(
		OpenRequest $request,
		OpenDecision $decision,
		OpenOperationToken $token,
	): OpenAnswer
	{
		if ($request->cause === OpenCause::StartEdit && $decision->stubKind !== StubKind::NoAccess)
		{
			return OpenAnswer::view(null, $request->currentView, new OpenDecision(
				OpenOutcome::View, $decision->reason, $decision->stubKind, $decision->defect, $decision->viewPermanent,
			), $token);
		}
		return $this->stub($decision, $token);
	}

	private function stub(OpenDecision $decision, OpenOperationToken $token): OpenAnswer
	{
		return OpenAnswer::stub($decision, ($this->renderStub)($decision, $token->traceId()), $token);
	}

	private function decision(OpenReason $reason): OpenDecision
	{
		return OpenReasonTable::classify(OpenSignal::host($reason), true);
	}

	private function viewDecision(OpenReason $reason, ?OpenCause $cause = null): OpenDecision
	{
		$decision = $this->decision($reason);
		return new OpenDecision(
			OpenOutcome::View, $reason, defect: $cause === OpenCause::ReopenLoop ? OpenDefect::ReopenLoop : $decision->defect,
			viewPermanent: $decision->viewPermanent,
		);
	}

	private function budget(OpenOperationToken $token, string $mode): OpeningBudget
	{
		return new OpeningBudget($this->callBudgetMs, remainingMs: $mode === 'edit' ? $token->operation()->remainingMs() : null);
	}
}
