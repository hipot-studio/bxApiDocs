<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Service;

use Bitrix\AiAssistant\Feedback\Survey\Analytics\SurveyAnalytics;
use Bitrix\AiAssistant\Feedback\Survey\Config\SurveyVersion;
use Bitrix\AiAssistant\Feedback\Survey\Config\SurveyVersionProvider;
use Bitrix\AiAssistant\Feedback\Survey\Dto\CompletionSignalDto;
use Bitrix\AiAssistant\Feedback\Survey\Dto\EligibilityContextDto;
use Bitrix\AiAssistant\Feedback\Survey\Dto\EligibilityDecisionDto;
use Bitrix\AiAssistant\Feedback\Survey\Dto\SurveyForm;
use Bitrix\AiAssistant\Feedback\Survey\Repository\SurveyFormRepository;
use Bitrix\AiAssistant\Feedback\Survey\Repository\SurveyStateRepository;
use Bitrix\Main\Type\DateTime;

/**
 * Decides whether the finished run of the agent may carry the survey form.
 *
 * The order of the checks is fixed by AC-009 and is a part of the contract: the cheap rules about
 * the survey and the user come first, the counter of successful runs grows only after the verdict
 * of the classifier, and the frequency limits are the last thing between the user and the form.
 * A refused decision is never final - the next successful run asks again.
 */
final class EligibilityService
{
	public const SKIP_KIND_POSTPONED = SurveyAnalytics::SKIP_KIND_POSTPONED;

	private SurveyVersionProvider $versionProvider;
	private SurveyStateRepository $stateRepository;
	private SurveyFormRepository $formRepository;
	private SampleBucketService $sampleBucketService;
	private SurveyAnalytics $analytics;

	public function __construct(
		?SurveyVersionProvider $versionProvider = null,
		?SurveyStateRepository $stateRepository = null,
		?SurveyFormRepository $formRepository = null,
		?SampleBucketService $sampleBucketService = null,
		?SurveyAnalytics $analytics = null,
	)
	{
		$this->versionProvider = $versionProvider ?? new SurveyVersionProvider();
		$this->stateRepository = $stateRepository ?? new SurveyStateRepository();
		$this->formRepository = $formRepository ?? new SurveyFormRepository();
		$this->sampleBucketService = $sampleBucketService ?? new SampleBucketService();
		$this->analytics = $analytics ?? new SurveyAnalytics();
	}

	/**
	 * Every refusal goes to the product analytics as it is, so the funnel of the survey stays
	 * readable from the outside: one place decides, one place reports the verdict.
	 */
	public function decide(EligibilityContextDto $context): EligibilityDecisionDto
	{
		$decision = $this->evaluate($context);
		$this->analytics->sendSuppressed($context, $decision);

		return $decision;
	}

	private function evaluate(EligibilityContextDto $context): EligibilityDecisionDto
	{
		$version = $this->versionProvider->getActive();
		if ($version === null)
		{
			return EligibilityDecisionDto::suppress(EligibilityDecisionDto::REASON_SURVEY_INACTIVE);
		}

		if (!$version->allowsRegion($context->region))
		{
			return EligibilityDecisionDto::suppress(EligibilityDecisionDto::REASON_REGION_EXCLUDED, $version);
		}

		if ($context->userType !== EligibilityContextDto::USER_TYPE_EMPLOYEE)
		{
			return EligibilityDecisionDto::suppress(EligibilityDecisionDto::REASON_USER_TYPE_EXCLUDED, $version);
		}

		if (!$this->sampleBucketService->isInSample($context->userId, $version))
		{
			return EligibilityDecisionDto::suppress(EligibilityDecisionDto::REASON_NOT_IN_SAMPLE, $version);
		}

		if (!$context->isAgentMode)
		{
			return EligibilityDecisionDto::suppress(EligibilityDecisionDto::REASON_NOT_AGENT_MODE, $version);
		}

		if (!$context->isRegularUserMessage)
		{
			return EligibilityDecisionDto::suppress(EligibilityDecisionDto::REASON_MESSAGE_TYPE_EXCLUDED, $version);
		}

		$signalRefusal = $this->checkSignal($context, $version);
		if ($signalRefusal !== null)
		{
			return $signalRefusal;
		}

		// Only a successful run counts, and only once: a repeated callback of the same run changes
		// nothing, so a retry of one user turn never buys an extra step towards the survey.
		$state = $this->stateRepository->incrementSuccessRun($context->userId, $version, $context->runId);

		if ($state->successRunCount < $version->minSuccessRuns)
		{
			return EligibilityDecisionDto::suppress(EligibilityDecisionDto::REASON_BELOW_MIN_SCENARIOS, $version);
		}

		$this->analytics->sendCandidate($context, $version, $state->successRunCount);

		if ($state->answerValue !== null || $state->isCompleted())
		{
			return EligibilityDecisionDto::suppress(EligibilityDecisionDto::REASON_ALREADY_ANSWERED, $version);
		}

		$openForm = $this->formRepository->getActiveForUser($context->userId, $version);
		if ($openForm !== null)
		{
			return $this->decideOnOpenForm($openForm, $version, $state->attemptCount);
		}

		if ($this->isOnCooldown($state->nextAllowedAt))
		{
			return EligibilityDecisionDto::suppress(EligibilityDecisionDto::REASON_COOLDOWN, $version);
		}

		if ($state->attemptCount >= $version->maxAttempts)
		{
			return EligibilityDecisionDto::suppress(EligibilityDecisionDto::REASON_MAX_ATTEMPTS, $version);
		}

		if (!$version->allowsLocale($context->languageCode))
		{
			return EligibilityDecisionDto::suppress(EligibilityDecisionDto::REASON_LOCALE_NOT_SUPPORTED, $version);
		}

		if ($context->userContinued)
		{
			return EligibilityDecisionDto::suppress(EligibilityDecisionDto::REASON_USER_CONTINUED, $version);
		}

		if (!$context->isFormBlockSupported)
		{
			return EligibilityDecisionDto::suppress(EligibilityDecisionDto::REASON_NOT_SUPPORTED, $version);
		}

		return EligibilityDecisionDto::allow($version, $context->userId, $context->runId);
	}

	private function checkSignal(EligibilityContextDto $context, SurveyVersion $version): ?EligibilityDecisionDto
	{
		$this->analytics->sendScenarioClassified($context, $version);

		$signal = $context->signal;
		if ($signal->status === CompletionSignalDto::STATUS_UNCERTAIN)
		{
			return EligibilityDecisionDto::suppress(EligibilityDecisionDto::REASON_CLASSIFIER_UNCERTAIN, $version);
		}

		if (!$signal->isCompletedSuccessfully())
		{
			return EligibilityDecisionDto::suppress(EligibilityDecisionDto::REASON_SCENARIO_NOT_COMPLETED, $version);
		}

		return null;
	}

	/**
	 * An open form of the user blocks the new one, but for two different reasons.
	 *
	 * A form nobody has read yet is simply waiting - it has spent no attempt and stays as it is. A
	 * form the user has read and left without an answer is the silent "later" of the user: there is
	 * no such button in the form, so this moment is the only place where the postponement can be
	 * recognized.
	 */
	private function decideOnOpenForm(
		SurveyForm $form,
		SurveyVersion $version,
		int $attemptCount,
	): EligibilityDecisionDto
	{
		if ($form->firstShownAt === null || $form->answerValue !== null)
		{
			return EligibilityDecisionDto::suppress(EligibilityDecisionDto::REASON_ACTIVE_FORM, $version);
		}

		$this->recognizePostponed($form, $version, $attemptCount);

		return EligibilityDecisionDto::suppress(EligibilityDecisionDto::REASON_POSTPONED, $version);
	}

	/**
	 * The attempt of the survey is already spent by the first show of this form, so the recognition
	 * only moves the form aside and asks again after the postponement interval of the version. The
	 * form itself stays alive and a late answer on it is counted as usual.
	 */
	private function recognizePostponed(SurveyForm $form, SurveyVersion $version, int $attemptCount): void
	{
		$postponeResult = $this->formRepository->postpone($form->formId);
		if (!$postponeResult->isSuccess())
		{
			return;
		}

		$nextAllowedAt = (new DateTime())->add($version->postponeDays . ' days');
		$this->stateRepository->postpone($form->userId, $version, $nextAllowedAt);

		$this->analytics->sendSkip($form, self::SKIP_KIND_POSTPONED, $attemptCount);
	}

	private function isOnCooldown(?DateTime $nextAllowedAt): bool
	{
		return $nextAllowedAt !== null && $nextAllowedAt->getTimestamp() > time();
	}
}
