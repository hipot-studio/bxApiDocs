<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Analytics;

use Bitrix\AiAssistant\Analytics\AnalyticsService;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\External\AiNode\Service\LanguageDirectiveBuilder;
use Bitrix\AiAssistant\Feedback\Survey\Config\SurveySalt;
use Bitrix\AiAssistant\Feedback\Survey\Config\SurveyVersion;
use Bitrix\AiAssistant\Feedback\Survey\Dto\EligibilityContextDto;
use Bitrix\AiAssistant\Feedback\Survey\Dto\EligibilityDecisionDto;
use Bitrix\AiAssistant\Feedback\Survey\Dto\SurveyForm;
use Bitrix\AiAssistant\Feedback\Survey\Service\SurveyFormBuilder;
use Bitrix\AiAssistant\Feedback\Survey\Service\SurveySubmitErrorReporter;
use Bitrix\Main\Analytics\AnalyticsEvent;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Web\Json;

/**
 * The nine events of the survey funnel (PRD section 7) and the only place that composes them.
 *
 * Every event is built the same way: the type carries the code of the survey, the p-fields carry
 * its version, the region of the portal, the language of the form and an anonymous key of the
 * user, and everything specific to the event travels as one JSON field. The events are read
 * together - the funnel from the classified scenario to the saved comment is one chain - so a
 * parameter must mean the same thing in all of them.
 *
 * What never leaves: the text the user has written. A comment is a fact here ("there is one") and
 * nothing more. The platform, the surface and the OS are not sent either - the show is counted by
 * the reading of the message and the portal does not know the device it was read on (owner
 * decision 10).
 *
 * Sending never breaks the turn it happens in: an event that cannot be composed or delivered goes
 * to the log, and a lost event of an accepted answer is reported as the error event of its step
 * (decision 11 of the ADR).
 */
class SurveyAnalytics
{
	public const EVENT_SCENARIO_CLASSIFIED = 'agent_feedback_scenario_classified';
	public const EVENT_CANDIDATE = 'agent_feedback_candidate';
	public const EVENT_DELIVERED = 'agent_feedback_delivered';
	public const EVENT_SHOW = 'agent_feedback_show';
	public const EVENT_ANSWER = 'agent_feedback_answer';
	public const EVENT_COMMENT_SUBMIT = 'agent_feedback_comment_submit';
	public const EVENT_SKIP = 'agent_feedback_skip';
	public const EVENT_SUPPRESSED = 'agent_feedback_suppressed';
	public const EVENT_SUBMIT_ERROR = 'agent_feedback_submit_error';

	public const SKIP_KIND_POSTPONED = 'postponed';

	/** The only trigger of the survey: the final answer of a finished agent run. */
	public const TRIGGER_AGENT_ANSWER = 'agent_answer';

	private const TOOL = 'ai';
	private const CATEGORY = 'chat_operations';

	private const ANONYMOUS_KEY_LENGTH = 16;

	/** The events that follow an accepted answer, by the step of the form they belong to. */
	private const SUBMIT_STEPS = [
		self::EVENT_ANSWER => SurveyFormBuilder::STEP_RATE,
		self::EVENT_COMMENT_SUBMIT => SurveyFormBuilder::STEP_COMMENT,
	];

	private ?AnalyticsService $analyticsService;
	private ?string $region;
	private ?string $languageCode;
	private ?string $salt;
	private ?TracedLogger $logger;

	/** @var array<int, string> */
	private array $resolvedLanguages = [];

	public function __construct(
		?AnalyticsService $analyticsService = null,
		?string $region = null,
		?string $languageCode = null,
		?string $salt = null,
		?TracedLogger $logger = null,
	)
	{
		$this->analyticsService = $analyticsService;
		$this->region = $region;
		$this->languageCode = $languageCode;
		$this->salt = $salt;
		$this->logger = $logger;
	}

	public function sendScenarioClassified(EligibilityContextDto $context, SurveyVersion $version): void
	{
		$this->send(
			self::EVENT_SCENARIO_CLASSIFIED,
			$version->code,
			$version->version,
			$context->userId,
			[
				'status' => $context->signal->status,
				'reason' => $context->signal->reason,
				'promptVersion' => $context->signal->promptVersion,
				'runId' => $context->runId,
			],
		);
	}

	public function sendCandidate(EligibilityContextDto $context, SurveyVersion $version, int $successRunCount): void
	{
		$this->send(
			self::EVENT_CANDIDATE,
			$version->code,
			$version->version,
			$context->userId,
			[
				'trigger' => self::TRIGGER_AGENT_ANSWER,
				'successRun' => $successRunCount,
				'runId' => $context->runId,
			],
		);
	}

	/**
	 * A refusal is a normal outcome of the funnel, so it is reported as it is.
	 *
	 * A decision taken before the survey version is known - there is no active survey at all -
	 * carries neither the code nor the version and is not reported: every event of the set is
	 * about one version of one survey, and there is nothing to attribute this one to.
	 */
	public function sendSuppressed(EligibilityContextDto $context, EligibilityDecisionDto $decision): void
	{
		$version = $decision->version;
		if ($decision->allowed || $version === null || $decision->suppressReason === null)
		{
			return;
		}

		$this->send(
			self::EVENT_SUPPRESSED,
			$version->code,
			$version->version,
			$context->userId,
			['reason' => $decision->suppressReason],
		);
	}

	public function sendDelivered(SurveyForm $form, int $chatId): void
	{
		$this->sendForForm($form, self::EVENT_DELIVERED, [
			'formId' => $form->formId,
			'chatId' => $chatId,
			'trigger' => self::TRIGGER_AGENT_ANSWER,
		]);
	}

	public function sendShow(SurveyForm $form, int $attempt, bool $isFirstShow): void
	{
		$this->sendForForm($form, self::EVENT_SHOW, [
			'formId' => $form->formId,
			'messageId' => $form->messageId,
			'attempt' => $attempt,
			'isFirstShow' => $isFirstShow,
			'trigger' => self::TRIGGER_AGENT_ANSWER,
		]);
	}

	public function sendAnswer(SurveyForm $form, string $answerValue, bool $hasComment): void
	{
		$this->sendForForm($form, self::EVENT_ANSWER, [
			'formId' => $form->formId,
			'answer' => $answerValue,
			'hasComment' => $hasComment,
			'trigger' => self::TRIGGER_AGENT_ANSWER,
		]);
	}

	public function sendCommentSubmit(SurveyForm $form): void
	{
		$this->sendForForm($form, self::EVENT_COMMENT_SUBMIT, [
			'formId' => $form->formId,
			'answer' => $form->answerValue,
			'hasComment' => $form->hasComment(),
		]);
	}

	public function sendSkip(SurveyForm $form, string $kind, int $attempt): void
	{
		$this->sendForForm($form, self::EVENT_SKIP, [
			'formId' => $form->formId,
			'kind' => $kind,
			'attempt' => $attempt,
		]);
	}

	public function sendSubmitError(SurveyForm $form, string $step, string $reason): void
	{
		$this->sendForForm($form, self::EVENT_SUBMIT_ERROR, [
			'formId' => $form->formId,
			'step' => $step,
			'reason' => $reason,
		]);
	}

	/**
	 * The key that stands for the user everywhere outside the portal: in the events and in the
	 * anonymized copy of the answers, which are read together and have to join on it.
	 *
	 * The salt of the survey keeps the key from being reversible - it is secret and never leaves
	 * the portal - and the absence of anything else keeps the key stable for the user: the same
	 * person is the same key in every chat, on every device and in every version of the survey.
	 */
	public function anonymousKey(int $userId): string
	{
		return substr(sha1($this->getSalt() . ':' . $userId), 0, self::ANONYMOUS_KEY_LENGTH);
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function sendForForm(SurveyForm $form, string $event, array $payload): void
	{
		$this->send($event, $form->surveyCode, $form->surveyVersion, $form->userId, $payload);
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function send(
		string $event,
		string $surveyCode,
		int $surveyVersion,
		int $userId,
		array $payload,
	): void
	{
		try
		{
			$this->deliver($event, $surveyCode, $surveyVersion, $userId, $payload);
		}
		catch (\Throwable $exception)
		{
			$this->reportLost($event, $surveyCode, $surveyVersion, $userId, $payload, $exception);
		}
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function deliver(
		string $event,
		string $surveyCode,
		int $surveyVersion,
		int $userId,
		array $payload,
	): void
	{
		$analyticsEvent = (new AnalyticsEvent($event, self::TOOL, self::CATEGORY))
			->setType($surveyCode)
			->setP1('surveyVersion_' . $surveyVersion)
			->setP2('region_' . $this->getRegion())
			->setP3('language_' . $this->getLanguageCode($userId))
			->setP4('userKey_' . $this->anonymousKey($userId))
			->setP5($this->packPayload($payload))
		;

		$this->getAnalyticsService()->sendPreparedEvent($analyticsEvent);
	}

	/**
	 * Every lost event goes to the log. A lost event of an accepted answer is also a failed step of
	 * the submit, so the error event of that step is tried once - never for the error event itself.
	 *
	 * @param array<string, mixed> $payload
	 */
	private function reportLost(
		string $event,
		string $surveyCode,
		int $surveyVersion,
		int $userId,
		array $payload,
		\Throwable $exception,
	): void
	{
		$step = self::SUBMIT_STEPS[$event] ?? null;
		$context = [
			'event' => $event,
			'formId' => $payload['formId'] ?? null,
			'step' => $step,
			'userId' => $userId,
		];

		$this->getLogger()->error(
			'Feedback survey analytics event is not sent',
			array_merge($context, ['exception' => $exception->getMessage()]),
		);

		if ($step === null)
		{
			return;
		}

		try
		{
			$this->deliver(self::EVENT_SUBMIT_ERROR, $surveyCode, $surveyVersion, $userId, [
				'formId' => $payload['formId'] ?? null,
				'step' => $step,
				'reason' => SurveySubmitErrorReporter::REASON_ANALYTICS,
			]);
		}
		catch (\Throwable $errorException)
		{
			$this->getLogger()->error(
				'Feedback survey analytics event is not sent',
				array_merge($context, [
					'event' => self::EVENT_SUBMIT_ERROR,
					'exception' => $errorException->getMessage(),
				]),
			);
		}
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function packPayload(array $payload): string
	{
		// AnalyticsEvent accepts no more than one literal underscore in p1-p5, and the values of the
		// funnel are full of them. The unicode escape survives parsing on the other side.
		return str_replace('_', '\u005f', Json::encode(array_filter(
			$payload,
			static fn(mixed $value): bool => $value !== null,
		)));
	}

	/**
	 * The region of the portal as every event and the anonymized copy of the answers report it.
	 */
	public function getRegion(): string
	{
		$this->region ??= (string)(Application::getInstance()->getLicense()->getRegion() ?? '');

		return $this->region;
	}

	/**
	 * The language the survey speaks to this user in, as the events and the anonymized copy of the
	 * answers report it.
	 */
	public function getLanguageCode(int $userId): string
	{
		if ($this->languageCode !== null)
		{
			return $this->languageCode;
		}

		return $this->resolvedLanguages[$userId] ??= (string)(new LanguageDirectiveBuilder())
			->resolveLanguageCode($userId)
		;
	}

	private function getSalt(): string
	{
		return $this->salt ??= SurveySalt::get();
	}

	private function getAnalyticsService(): AnalyticsService
	{
		return $this->analyticsService ??= ServiceLocator::getInstance()->get(AnalyticsService::class);
	}

	private function getLogger(): TracedLogger
	{
		return $this->logger ??= ServiceLocator::getInstance()->get(TracedLogger::class);
	}
}
