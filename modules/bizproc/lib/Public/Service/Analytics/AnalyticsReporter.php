<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\Analytics;

use Bitrix\Bizproc\Api\Response\WorkflowTemplateHistoryService\RecordPublicationResponse;
use Bitrix\Bizproc\Api\Response\WorkflowTemplateService\SaveTemplateResponse;
use Bitrix\Bizproc\Internal\Service\Analytics\BizprocEvent;
use Bitrix\Bizproc\Internal\Service\Analytics\DeliveryAwareSenderInterface;
use Bitrix\Bizproc\Internal\Service\Analytics\ErrorCategoryResolver;
use Bitrix\Bizproc\Internal\Service\Analytics\EventSenderInterface;
use Bitrix\Bizproc\Internal\Service\Analytics\MainEventSender;
use Bitrix\Bizproc\Internal\Service\Analytics\RunFilter;
use Bitrix\Bizproc\Internal\Service\Analytics\TemplatePublicationFacts;
use Bitrix\Bizproc\Internal\Service\Analytics\TemplateOrigin;
use Bitrix\Bizproc\Public\Feature\Analytics\AnalyticsMarkupFlag;
use Bitrix\Main\Analytics\AnalyticsEvent;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\Context;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Diag\LoggerFactory;
use Closure;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * The one way the product analytics events of bizproc leave the module: a point of the markup reports its fact
 * here, and the reporter turns it into an event of the dictionary.
 *
 * The markup is never a part of what it reports: a reporter that is not active - disabled, or with nowhere to
 * deliver an event to - returns before a fact is built, and a failure of the building or of the sending ends as
 * a warning in the log, never at the caller. Every event names its user: the one of the fact or zero, so main
 * never puts the user of the hit in its place.
 */
final class AnalyticsReporter
{
	private const LOGGER_ID = 'bizproc.analytics';
	private const UNKNOWN_ACTIVITY = 'unknown';

	/**
	 * @param EventSenderInterface $sender where the events go; a test puts a capturing one in place of main
	 * @param LoggerInterface|null $logger where the failures go; null takes the logger of the module
	 * @param bool $enabled false makes every report return before its fact is built
	 */
	public function __construct(
		private readonly EventSenderInterface $sender = new MainEventSender(),
		private ?LoggerInterface $logger = null,
		private readonly bool $enabled = true,
	)
	{
	}

	/**
	 * Returns the reporter of the call. An instance put into the service locator - a double of a test or a local
	 * override - wins over everything, otherwise the flag of the markup decides. The reporter is never registered
	 * in .settings.php: the locator would always hold an instance then, and the flag would never be asked.
	 * Nothing is kept in a static, so a flag switched off takes effect on the next call.
	 *
	 * @return self
	 */
	public static function get(): self
	{
		try
		{
			$locator = ServiceLocator::getInstance();
			if ($locator->has(self::class))
			{
				return $locator->get(self::class);
			}

			return Feature::isDisabled(AnalyticsMarkupFlag::class, new Context()) ? self::disabled() : new self();
		}
		catch (Throwable $error)
		{
			$reporter = self::disabled();
			$reporter->warn('Bizproc: the product analytics reporter was not resolved', $error);

			return $reporter;
		}
	}

	/**
	 * Returns a reporter that neither builds nor sends anything.
	 *
	 * @return self
	 */
	public static function disabled(): self
	{
		return new self(enabled: false);
	}

	/**
	 * Whether a report builds and sends its fact: the reporter is enabled and its sender has somewhere to deliver
	 * the event to. A sender that does not tell it counts as one that delivers.
	 *
	 * @return bool
	 */
	public function isActive(): bool
	{
		if (!$this->enabled)
		{
			return false;
		}

		return !$this->sender instanceof DeliveryAwareSenderInterface || $this->sender->isDeliverable();
	}

	/**
	 * Sends an event the caller has built.
	 *
	 * @param BizprocEvent $event
	 * @return void
	 */
	public function send(BizprocEvent $event): void
	{
		$this->report(static fn(): BizprocEvent => $event);
	}

	/**
	 * Reports the opening of an editor of templates. The template goes with an existing one only, the trigger
	 * with the creation of a template from it only. The origin of the template goes with every opening: the opened
	 * editor and from scratch for a template being created, read from the row for an existing one.
	 *
	 * @param bool $isNewEditor
	 * @param string $mode create, edit or view
	 * @param EntryPoint $from
	 * @param int $templateId zero for a template being created
	 * @param string|null $startTrigger
	 * @param int $userId
	 * @return void
	 */
	public function editorOpened(
		bool $isNewEditor,
		string $mode,
		EntryPoint $from,
		int $templateId,
		?string $startTrigger,
		int $userId,
	): void
	{
		$this->report(
			function () use ($isNewEditor, $mode, $from, $templateId, $startTrigger, $userId): BizprocEvent {
				$trigger = $mode === Dictionary::TYPE_CREATE ? (string)$startTrigger : '';
				$origin = $this->originOf($templateId, $isNewEditor);

				return
					(new BizprocEvent(Dictionary::EVENT_EDITOR_OPEN, Dictionary::CATEGORY_EDITOR))
						->section($isNewEditor ? Dictionary::SECTION_NEW : Dictionary::SECTION_LEGACY)
						->type($mode)
						->status(AnalyticsEvent::STATUS_SUCCESS)
						->userId(self::userIdOf($userId))
						->param(Dictionary::P_FROM, $from->value)
						->param(Dictionary::P_TEMPLATE, self::idOrEmpty($templateId))
						->param(Dictionary::P_TRIGGER, $trigger)
						->param(Dictionary::P_CREATED, $origin->createdIn ?? '')
						->param(Dictionary::P_METHOD, $origin->method?->value ?? '')
				;
			},
		);
	}

	/**
	 * Reports the first change of a template in a cycle of editing.
	 *
	 * @param int $templateId
	 * @param string $source a value of TemplateChangeRequestSource
	 * @param int $userId
	 * @return void
	 */
	public function templateChanged(int $templateId, string $source, int $userId): void
	{
		$this->report(
			static function () use ($templateId, $source, $userId): BizprocEvent {
				return
					(new BizprocEvent(Dictionary::EVENT_TEMPLATE_CHANGE, Dictionary::CATEGORY_EDITOR))
						->section(Dictionary::SECTION_NEW)
						->type(Dictionary::TYPE_FIRST)
						->status(AnalyticsEvent::STATUS_SUCCESS)
						->userId(self::userIdOf($userId))
						->param(Dictionary::P_TEMPLATE, self::idOrEmpty($templateId))
						->param(Dictionary::P_SOURCE, $source)
				;
			},
		);
	}

	/**
	 * Reports a publication of a template, with the origin of the template read from its row.
	 *
	 * @param int $templateId
	 * @param string $section new or legacy: the editor the published graph belongs to
	 * @param string $kind first, repeat or pilot
	 * @param int $blocks
	 * @param int $userId
	 * @return void
	 */
	public function templatePublished(int $templateId, string $section, string $kind, int $blocks, int $userId): void
	{
		$this->report(
			fn(): BizprocEvent => $this->publishedEvent($templateId, $section, $kind, $blocks, $userId),
		);
	}

	/**
	 * Reports what a write of a template published, told by the answer of the write. The owner of the transaction
	 * of the write calls it once that transaction is committed; an answer of a write that published nothing
	 * reports nothing.
	 *
	 * @param int $templateId
	 * @param SaveTemplateResponse|RecordPublicationResponse $response
	 * @param int $userId
	 * @return void
	 */
	public function templatePublicationRecorded(
		int $templateId,
		SaveTemplateResponse|RecordPublicationResponse $response,
		int $userId,
	): void
	{
		$this->report(
			fn(): ?BizprocEvent => $this->publicationEventOf($templateId, $response->getPublicationFacts(), $userId),
		);
	}

	/**
	 * Reports a publication of a snapshot of a template to a pilot audience. A snapshot that is no graph of the new
	 * editor reports nothing.
	 *
	 * @param int $templateId
	 * @param array $executableFields the published snapshot
	 * @param int $userId
	 * @return void
	 */
	public function pilotPublished(int $templateId, array $executableFields, int $userId): void
	{
		$this->report(
			fn(): ?BizprocEvent => $this->publicationEventOf(
				$templateId,
				TemplatePublicationFacts::forPilot($executableFields),
				$userId,
			),
		);
	}

	/**
	 * Reports the start of a process; a run the analytics does not speak about is skipped.
	 *
	 * @param \CBPActivity $root the root activity of the started process
	 * @param int $templateId
	 * @param string $workflowId
	 * @param int $userId the user who started the process, zero for none
	 * @return void
	 */
	public function workflowStarted(\CBPActivity $root, int $templateId, string $workflowId, int $userId): void
	{
		$this->report(
			static function () use ($root, $templateId, $workflowId, $userId): ?BizprocEvent {
				if (!self::isReportableRun($root, $root->workflow))
				{
					return null;
				}

				// the run type occupies p3; the empty error slot keeps the editor in p5
				return
					self::runtimeEvent(Dictionary::EVENT_WORKFLOW_START, $root, AnalyticsEvent::STATUS_SUCCESS)
						->userId(self::userIdOf($userId))
						->param(Dictionary::P_TEMPLATE, self::idOrEmpty($templateId))
						->param(Dictionary::P_WORKFLOW, $workflowId)
						->param(Dictionary::P_RUN, self::agentRunKindOf($root))
						->param(Dictionary::P_ERROR, '')
						->param(Dictionary::P_CREATED, self::createdInOf($root))
				;
			},
		);
	}

	/**
	 * Reports a failure of a node: the template, the instance and the user who started the process are taken
	 * from its root. Nodes do not name the cause yet, so a call without a category reports an unknown one.
	 *
	 * @param \CBPActivity $activity the failed node
	 * @param string|null $category a category of the dictionary, anything else counts as unknown
	 * @return void
	 */
	public function nodeFailed(\CBPActivity $activity, ?string $category = null): void
	{
		$this->report(
			static function () use ($activity, $category): ?BizprocEvent {
				$root = $activity->getRootActivity();
				if (!self::isReportableRun($root, $activity->workflow))
				{
					return null;
				}

				return
					self::runtimeEvent(Dictionary::EVENT_NODE_ERROR, $root, AnalyticsEvent::STATUS_ERROR)
						->userId(self::starterOf($root))
						->param(Dictionary::P_TEMPLATE, self::idOrEmpty((int)$root->getWorkflowTemplateId()))
						->param(Dictionary::P_WORKFLOW, (string)$activity->getWorkflowInstanceId())
						->param(Dictionary::P_ACTIVITY, $activity->getType())
						->param(Dictionary::P_ERROR, ErrorCategoryResolver::normalize($category))
						->param(Dictionary::P_CREATED, self::createdInOf($root))
				;
			},
		);
	}

	/**
	 * Reports the outcome of a process: an error when it ends with one, a cancel when it is terminated without
	 * one, a success otherwise. A status that is not final reports nothing.
	 *
	 * @param \CBPWorkflow $workflow
	 * @param int $status the new status of the workflow, a value of \CBPWorkflowStatus
	 * @param Throwable|null $error what the workflow was terminated with
	 * @param string|null $faultActivityType the type of the activity that failed first, null when unknown
	 * @return void
	 */
	public function workflowFinished(
		\CBPWorkflow $workflow,
		int $status,
		?Throwable $error,
		?string $faultActivityType,
	): void
	{
		$this->report(
			static function () use ($workflow, $status, $error, $faultActivityType): ?BizprocEvent {
				$outcome = self::outcomeOf($status, $error);
				$root = $workflow->getRootActivity();
				if ($outcome === null || !self::isReportableRun($root, $workflow))
				{
					return null;
				}

				$failedActivity = '';
				$errorCategory = '';
				if ($error !== null)
				{
					$failedActivity = $faultActivityType ?: self::UNKNOWN_ACTIVITY;
					$errorCategory = ErrorCategoryResolver::categoryOf($error);
				}

				return
					self::runtimeEvent(Dictionary::EVENT_WORKFLOW_FINISH, $root, $outcome)
						->userId(self::starterOf($root))
						->param(Dictionary::P_TEMPLATE, self::idOrEmpty($workflow->getTemplateId()))
						->param(Dictionary::P_WORKFLOW, (string)$workflow->getInstanceId())
						->param(Dictionary::P_ACTIVITY, $failedActivity)
						->param(Dictionary::P_ERROR, $errorCategory)
						->param(Dictionary::P_CREATED, self::createdInOf($root))
				;
			},
		);
	}

	/**
	 * @param Closure(): ?BizprocEvent $build null when the fact is not one the analytics speaks about
	 */
	private function report(Closure $build): void
	{
		try
		{
			if (!$this->isActive())
			{
				return;
			}

			$event = $build();
			if ($event !== null)
			{
				$this->sender->send($event);
			}
		}
		catch (Throwable $error)
		{
			$this->warn('Bizproc: a product analytics event was not sent', $error);
		}
	}

	/**
	 * The origin is a detail of the event: an origin that fails to be read leaves the event without it.
	 */
	private function originOf(int $templateId, bool $isNewEditor): TemplateOrigin
	{
		if ($templateId <= 0)
		{
			return TemplateOrigin::ofNewTemplate($isNewEditor);
		}

		try
		{
			return TemplateOrigin::read($templateId);
		}
		catch (Throwable $error)
		{
			$this->warn('Bizproc: the origin of a template was not read for a product analytics event', $error);

			return new TemplateOrigin(null, null);
		}
	}

	private function publicationEventOf(
		int $templateId,
		?TemplatePublicationFacts $facts,
		int $userId,
	): ?BizprocEvent
	{
		if ($facts === null || !$facts->isReportable())
		{
			return null;
		}

		return $this->publishedEvent(
			$templateId,
			$facts->section(),
			$facts->kind()->value,
			$facts->blocks(),
			$userId,
		);
	}

	private function publishedEvent(
		int $templateId,
		string $section,
		string $kind,
		int $blocks,
		int $userId,
	): BizprocEvent
	{
		$origin = $this->originOf($templateId, $section === Dictionary::SECTION_NEW);

		return
			(new BizprocEvent(Dictionary::EVENT_TEMPLATE_PUBLISH, Dictionary::CATEGORY_EDITOR))
				->section($section)
				->type($kind)
				->status(AnalyticsEvent::STATUS_SUCCESS)
				->userId(self::userIdOf($userId))
				->param(Dictionary::P_TEMPLATE, self::idOrEmpty($templateId))
				->param(Dictionary::P_BLOCKS, $blocks)
				->param(Dictionary::P_CREATED, $origin->createdIn ?? '')
				->param(Dictionary::P_METHOD, $origin->method?->value ?? '')
		;
	}

	private static function runtimeEvent(string $name, \CBPActivity $root, string $status): BizprocEvent
	{
		return
			(new BizprocEvent($name, Dictionary::CATEGORY_RUNTIME))
				->section(self::sectionOf($root))
				->type(Dictionary::startType($root->getDocumentEventType()))
				->status($status)
		;
	}

	private static function isReportableRun(\CBPActivity $root, mixed $workflow): bool
	{
		return RunFilter::isReportable($root, $workflow instanceof \CBPWorkflow ? $workflow : null);
	}

	private static function sectionOf(\CBPActivity $root): string
	{
		return $root->getTemplateContext()?->isAgent ? Dictionary::SECTION_AGENT : Dictionary::SECTION_PROCESS;
	}

	/**
	 * The editor the template of a process was created in, told without a query: by the context of the root when
	 * it knows it apart from the graph, by the root of the graph otherwise - a process started before the release
	 * has no context at all.
	 */
	private static function createdInOf(\CBPActivity $root): string
	{
		return $root->getTemplateContext()?->createdIn ?: TemplateOrigin::createdInOfRoot($root);
	}

	private static function agentRunKindOf(\CBPActivity $root): string
	{
		if (!$root->getTemplateContext()?->isAgent)
		{
			return '';
		}

		if (!$root->isPropertyExists(\CBPDocument::PARAM_AGENT_RUN_KIND))
		{
			return Dictionary::startType($root->getDocumentEventType()) === 'manual' ? 'user' : '';
		}

		$kind = $root->getRawPropertyValue(\CBPDocument::PARAM_AGENT_RUN_KIND);

		return in_array($kind, Dictionary::runTypes(), true) ? $kind : '';
	}

	/**
	 * The user who started the process, read raw: the property holds an id, not an expression to evaluate. Zero for
	 * a process of the system.
	 */
	private static function starterOf(\CBPActivity $root): int
	{
		$targetUser = $root->getRawPropertyValue(\CBPDocument::PARAM_TAGRET_USER);
		$userId = is_scalar($targetUser) ? (int)\CBPHelper::stripUserPrefix((string)$targetUser) : 0;

		return self::userIdOf($userId);
	}

	private static function outcomeOf(int $status, ?Throwable $error): ?string
	{
		if ($status !== \CBPWorkflowStatus::Completed && $status !== \CBPWorkflowStatus::Terminated)
		{
			return null;
		}

		if ($error !== null)
		{
			return AnalyticsEvent::STATUS_ERROR;
		}

		if ($status === \CBPWorkflowStatus::Terminated)
		{
			return AnalyticsEvent::STATUS_CANCEL;
		}

		return AnalyticsEvent::STATUS_SUCCESS;
	}

	/**
	 * The user of an event is always told: zero stands for none, and main takes no user of the hit for it then.
	 */
	private static function userIdOf(int $userId): int
	{
		return max(0, $userId);
	}

	/**
	 * An id is written only when positive, and the empty value keeps the slot of the parameter.
	 */
	private static function idOrEmpty(int $id): int|string
	{
		return $id > 0 ? $id : '';
	}

	private function warn(string $message, Throwable $error): void
	{
		try
		{
			$this->getLogger()->warning($message, [
				'error' => $error->getMessage(),
				'errorClass' => $error::class,
			]);
		}
		catch (Throwable)
		{
			// a broken log must not reach the code the event was reported from either
		}
	}

	private function getLogger(): LoggerInterface
	{
		return $this->logger ??= (new LoggerFactory())->createById(self::LOGGER_ID) ?? new NullLogger();
	}
}
