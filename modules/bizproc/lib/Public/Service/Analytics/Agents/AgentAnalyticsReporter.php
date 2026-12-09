<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\Analytics\Agents;

use Bitrix\Bizproc\Internal\Service\Analytics\BizprocEvent;
use Bitrix\Bizproc\Internal\Service\Analytics\RunFilter;
use Bitrix\Bizproc\Public\Feature\Analytics\AnalyticsMarkupFlag;
use Bitrix\Bizproc\Public\Service\Analytics\AnalyticsReporter;
use Bitrix\Main\Analytics\AnalyticsEvent;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\Context;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Diag\LoggerFactory;
use Closure;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

final class AgentAnalyticsReporter
{
	public function __construct(private ?LoggerInterface $logger = null, private readonly bool $enabled = true)
	{
	}

	/**
	 * Returns a test override from the locator, or a reporter controlled by the common markup flag.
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
			$reporter->warn($error);

			return $reporter;
		}
	}

	/**
	 * Returns a reporter that neither builds nor sends events.
	 *
	 * @return self
	 */
	public static function disabled(): self
	{
		return new self(enabled: false);
	}

	/**
	 * Reports the first rendering of the section, or a region/module refusal to open it.
	 *
	 * @param int $userId
	 * @param ?string $reason
	 * @return void
	 */
	public function sectionOpened(int $userId, ?string $reason = null): void
	{
		$this->report(static function () use ($userId, $reason): BizprocEvent {
			if ($reason !== null)
			{
				self::requireValue('opening', $reason);
			}

			return self::event(AgentsDictionary::EVENT_AGENTS_OPEN, 'agents', '', 'agents',
				$reason === null ? AnalyticsEvent::STATUS_SUCCESS : AnalyticsEvent::STATUS_ERROR, $userId,
				[[AgentsDictionary::P_REASON, $reason ?? ''], ['', ''], ['', ''], ['', '']]);
		});
	}

	/**
	 * Reports an attempted connection, including a refusal before resolving the source template.
	 *
	 * @param string $kind
	 * @param string $originCode
	 * @param int $userId
	 * @return void
	 */
	public function connectAttempted(string $kind, string $originCode, int $userId): void
	{
		$this->report(static function () use ($kind, $originCode, $userId): BizprocEvent {
			self::requireConnectKind($kind, $originCode);

			return self::event(AgentsDictionary::EVENT_AGENT_CONNECT, 'agents', $kind, 'agents',
				AnalyticsEvent::STATUS_ATTEMPT, $userId,
				[['', ''], ['', ''], [AgentsDictionary::P_ORIGIN, $originCode], ['', '']]);
		});
	}

	/**
	 * Reports the successful start of a connected copy; setup confirmation is a separate fact.
	 *
	 * @param string $kind
	 * @param string $originCode
	 * @param int $userId
	 * @param int $templateId
	 * @param string $method
	 * @return void
	 */
	public function connectSucceeded(
		string $kind,
		string $originCode,
		int $userId,
		int $templateId,
		string $method,
	): void
	{
		$this->report(static fn(): BizprocEvent => self::successEvent(
			AgentsDictionary::EVENT_AGENT_CONNECT, $kind, $originCode, $userId, $templateId, $method, 'agents',
		));
	}

	/**
	 * Reports a connection refusal by its machine code, never by its localized message.
	 *
	 * @param string $kind
	 * @param string $originCode
	 * @param int $userId
	 * @param string $errorCode
	 * @return void
	 */
	public function connectRefused(string $kind, string $originCode, int $userId, string $errorCode): void
	{
		$this->report(static function () use ($kind, $originCode, $userId, $errorCode): BizprocEvent {
			self::requireConnectKind($kind, $originCode);
			$code = AgentsDictionary::normalizeErrorCode($errorCode);
			if ($kind === 'unknown' && !in_array($code, ['access-denied', 'ai-agents-unavailable-by-region'], true))
			{
				throw new InvalidArgumentException('Unknown agent kind is reserved for pre-resolution refusals');
			}

			return self::event(AgentsDictionary::EVENT_AGENT_CONNECT, 'agents', $kind, 'agents',
				AnalyticsEvent::STATUS_ERROR, $userId, [
					[AgentsDictionary::P_REASON, AgentsDictionary::refusalCategory($code)],
					['', ''],
					[AgentsDictionary::P_ORIGIN, $originCode],
					[AgentsDictionary::P_ERROR, $code],
				]);
		});
	}

	/**
	 * Reports an enabled and confirmed agent copy at its final successful activation point.
	 *
	 * @param string $kind
	 * @param string $originCode
	 * @param int $userId
	 * @param int $templateId
	 * @param string $method
	 * @param string $section
	 * @return void
	 */
	public function agentActivated(
		string $kind,
		string $originCode,
		int $userId,
		int $templateId,
		string $method,
		string $section = 'agents',
	): void
	{
		$this->report(static fn(): BizprocEvent => self::successEvent(
			AgentsDictionary::EVENT_AGENT_ACTIVATE, $kind, $originCode, $userId, $templateId, $method, $section,
		));
	}

	/**
	 * Reports an agent template saved by REST before reading the response back.
	 *
	 * @param int $templateId
	 * @param int $userId
	 * @return void
	 */
	public function agentCreated(int $templateId, int $userId): void
	{
		$this->report(static fn(): BizprocEvent => self::successEvent(
			AgentsDictionary::EVENT_AGENT_CREATE, 'user', '', $userId, $templateId, 'scratch', 'agents',
		));
	}

	/**
	 * Reports a pre-request block; a request identifier may not have been born yet.
	 *
	 * @param \CBPActivity $activity
	 * @param string $node
	 * @param ?string $requestId
	 * @param string $reason
	 * @return void
	 */
	public function aiRequestBlocked(\CBPActivity $activity, string $node, ?string $requestId, string $reason): void
	{
		$this->report(static fn(): ?BizprocEvent => self::aiEvent(
			$activity, $node, $requestId, AnalyticsEvent::STATUS_ERROR, AgentsDictionary::blockReason($reason), true,
		));
	}

	/**
	 * Reports a request only after the node successfully queued it.
	 *
	 * @param \CBPActivity $activity
	 * @param string $node
	 * @param string $requestId
	 * @return void
	 */
	public function aiRequestStarted(\CBPActivity $activity, string $node, string $requestId): void
	{
		$this->report(static fn(): ?BizprocEvent => self::aiEvent(
			$activity, $node, $requestId, AnalyticsEvent::STATUS_ATTEMPT, '', false,
		));
	}

	/**
	 * Reports the terminal outcome of a queued AI request.
	 *
	 * @param \CBPActivity $activity
	 * @param string $node
	 * @param string $requestId
	 * @param string $status
	 * @param ?string $errorCode
	 * @return void
	 */
	public function aiRequestFinished(
		\CBPActivity $activity,
		string $node,
		string $requestId,
		string $status,
		?string $errorCode = null,
	): void
	{
		$this->report(static function () use ($activity, $node, $requestId, $status, $errorCode): ?BizprocEvent {
			if (!in_array($status, [AnalyticsEvent::STATUS_SUCCESS, AnalyticsEvent::STATUS_ERROR,
				AnalyticsEvent::STATUS_CANCEL], true))
			{
				throw new InvalidArgumentException('Invalid terminal AI request status');
			}

			return self::aiEvent($activity, $node, $requestId, $status,
				$status === AnalyticsEvent::STATUS_ERROR ? AgentsDictionary::errorCategory($errorCode ?? '') : '', false);
		});
	}

	private static function successEvent(
		string $name,
		string $kind,
		string $originCode,
		int $userId,
		int $templateId,
		string $method,
		string $section,
	): BizprocEvent
	{
		self::requireConnectKind($kind, $originCode);
		if ($kind === 'unknown')
		{
			throw new InvalidArgumentException('A successful agent event requires a resolved kind');
		}
		self::requireTemplateId($templateId);
		self::requireValue('method', $method);
		self::requireValue('section', $section);

		return self::event($name, 'agents', $kind, $section, AnalyticsEvent::STATUS_SUCCESS, $userId, [
			[AgentsDictionary::P_TEMPLATE, $templateId],
			[AgentsDictionary::P_METHOD, $method],
			[AgentsDictionary::P_ORIGIN, $originCode],
			['', ''],
		]);
	}

	private static function aiEvent(
		\CBPActivity $activity,
		string $node,
		?string $requestId,
		string $status,
		string $cause,
		bool $blocked,
	): ?BizprocEvent
	{
		$root = $activity->getRootActivity();
		$workflow = $activity->workflow instanceof \CBPWorkflow ? $activity->workflow : null;
		if (!RunFilter::isReportable($root, $workflow) || $root->getTemplateContext()?->isAgent !== true)
		{
			return null;
		}

		$templateId = (int)$root->getWorkflowTemplateId();
		self::requireTemplateId($templateId);
		$workflowId = (string)$activity->getWorkflowInstanceId();
		if ($workflowId === '' || (!$blocked && ($requestId === null || $requestId === '')))
		{
			throw new InvalidArgumentException('An AI analytics event requires workflow and request identifiers');
		}
		self::requireValue('node', $node);
		$starter = $root->getRawPropertyValue(\CBPDocument::PARAM_TAGRET_USER);
		$userId = is_scalar($starter) ? (int)\CBPHelper::stripUserPrefix((string)$starter) : 0;

		return self::event($blocked ? AgentsDictionary::EVENT_AI_REQUEST_BLOCKED : AgentsDictionary::EVENT_AI_REQUEST,
			'agent_ai', $node, 'agent', $status, $userId, [
				[AgentsDictionary::P_TEMPLATE, $templateId],
				[AgentsDictionary::P_WORKFLOW, $workflowId],
				[AgentsDictionary::P_REQUEST, $requestId ?? ''],
				[$blocked ? AgentsDictionary::P_REASON : AgentsDictionary::P_ERROR, $cause],
			]);
	}

	private static function event(
		string $name,
		string $category,
		string $type,
		string $section,
		string $status,
		int $userId,
		array $params,
	): BizprocEvent
	{
		$event = (new BizprocEvent($name, $category))->section($section)->status($status)->userId(max(0, $userId));
		if ($type !== '')
		{
			$event->type($type);
		}
		foreach ($params as [$key, $value])
		{
			$event->param($key, $value);
		}

		return $event->param(AgentsDictionary::P_CONTRACT, AgentsDictionary::CONTRACT_VERSION);
	}

	private function report(Closure $build): void
	{
		try
		{
			if (!$this->enabled)
			{
				return;
			}
			$reporter = AnalyticsReporter::get();
			if (!$reporter->isActive())
			{
				return;
			}
			$event = $build();
			if ($event !== null)
			{
				$reporter->send($event);
			}
		}
		catch (Throwable $error)
		{
			$this->warn($error);
		}
	}

	private static function requireConnectKind(string $kind, string $originCode): void
	{
		if (!AgentsDictionary::isConnectKind($kind, $originCode))
		{
			throw new InvalidArgumentException('Invalid agent kind or origin');
		}
	}

	private static function requireTemplateId(int $templateId): void
	{
		if ($templateId <= 0)
		{
			throw new InvalidArgumentException('An agent analytics event requires a positive template identifier');
		}
	}

	private static function requireValue(string $field, string $value): void
	{
		if (!in_array($value, AgentsDictionary::values($field), true))
		{
			throw new InvalidArgumentException('Invalid agent analytics value for ' . $field);
		}
	}

	private function warn(Throwable $error): void
	{
		try
		{
			$this->logger ??= (new LoggerFactory())->createById('bizproc.analytics') ?? new NullLogger();
			$this->logger->warning('Bizproc: an agent analytics event was not sent', ['errorClass' => $error::class]);
		}
		catch (Throwable)
		{
			// Logging must not affect the operation being reported either.
		}
	}
}
