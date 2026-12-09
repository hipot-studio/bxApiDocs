<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\Analytics\Agents;

use Bitrix\Bizproc\Api\Enum\Template\CreationMethod;
use InvalidArgumentException;

final class AgentsDictionary
{
	public const CATEGORY_AGENTS = 'agents';
	public const CATEGORY_AGENT_AI = 'agent_ai';
	public const EVENT_AGENTS_OPEN = 'agents_open';
	public const EVENT_AGENT_CONNECT = 'agent_connect';
	public const EVENT_AGENT_ACTIVATE = 'agent_activate';
	public const EVENT_AGENT_CREATE = 'agent_create';
	public const EVENT_AI_REQUEST_BLOCKED = 'ai_request_blocked';
	public const EVENT_AI_REQUEST = 'ai_request';
	public const P_TEMPLATE = 'template';
	public const P_WORKFLOW = 'workflow';
	public const P_REQUEST = 'request';
	public const P_METHOD = 'method';
	public const P_ORIGIN = 'origin';
	public const P_ERROR = 'error';
	public const P_REASON = 'reason';
	public const P_RUN = 'run';
	public const P_CONTRACT = 'contract';
	public const CONTRACT_VERSION = 'v1';

	/**
	 * Returns a closed set of contract values; identifiers and origin codes are supplied by the caller.
	 *
	 * @param string $field
	 * @return array
	 */
	public static function values(string $field): array
	{
		return match ($field)
		{
			'category' => [self::CATEGORY_AGENTS, self::CATEGORY_AGENT_AI],
			'event' => [
				self::EVENT_AGENTS_OPEN, self::EVENT_AGENT_CONNECT, self::EVENT_AGENT_ACTIVATE,
				self::EVENT_AGENT_CREATE, self::EVENT_AI_REQUEST_BLOCKED, self::EVENT_AI_REQUEST,
			],
			'method' => array_column(CreationMethod::cases(), 'value'),
			'kind' => ['system', 'user', 'unknown'],
			'node' => ['agent', 'search', 'processing'],
			'section' => ['agents', 'scenario', 'managed'],
			'opening' => ['region', 'module'],
			'refusal' => ['region', 'tariff', 'access', 'module', 'system'],
			'error' => [
				'setup', 'activation', 'tariff', 'region', 'limit', 'queue', 'model', 'tool', 'format',
				'timeout', 'orchestration', 'cancel', 'system',
			],
			'reason' => [
				'region', 'tariff', 'limit', 'rate', 'disabled', 'setup', 'capability', 'agreement',
				'provider', 'endpoint', 'queue', 'system',
			],
			'run' => ['setup', 'restart', 'schedule', 'message', 'user', 'module'],
			'contract' => [self::CONTRACT_VERSION],
			'template', 'workflow', 'request', 'origin' => [],
			default => throw new InvalidArgumentException('Unknown agent analytics field: ' . $field),
		};
	}

	/**
	 * Normalizes a machine error code without interpreting a localized error message.
	 *
	 * @param string $raw
	 * @return string
	 */
	public static function normalizeErrorCode(string $raw): string
	{
		$code = preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1-$2', $raw);
		$code = preg_replace('/([a-z0-9])([A-Z])/', '$1-$2', $code);

		return strtolower(str_replace('_', '-', $code));
	}

	/**
	 * Categorizes a connection refusal; an unrecognized or uncoded failure is a system failure.
	 *
	 * @param string $raw
	 * @return string
	 */
	public static function refusalCategory(string $raw): string
	{
		return match (self::normalizeErrorCode($raw))
		{
			'region', 'ai-agents-unavailable-by-region' => 'region',
			'tariff', 'ai-agents-unavailable-by-tariff' => 'tariff',
			'access', 'access-denied' => 'access',
			'module', 'module-not-installed' => 'module',
			default => 'system',
		};
	}

	/**
	 * Returns an AI error category from the v1 dictionary, falling back to system.
	 *
	 * @param string $raw
	 * @return string
	 */
	public static function errorCategory(string $raw): string
	{
		$code = self::normalizeErrorCode($raw);

		return in_array($code, self::values('error'), true) ? $code : 'system';
	}

	/**
	 * Returns an AI blocking reason from the v1 dictionary, falling back to system.
	 *
	 * @param string $raw
	 * @return string
	 */
	public static function blockReason(string $raw): string
	{
		$code = self::normalizeErrorCode($raw);
		$reason = match ($code)
		{
			'must-agree-with-agreement' => 'agreement',
			'service-is-not-available-by-tariff' => 'tariff',
			'current-provider-is-expired' => 'provider',
			'limit-is-exceeded-baas-rate-limit' => 'rate',
			default => $code,
		};
		if ($reason === 'limit-is-exceeded' || str_starts_with($reason, 'limit-is-exceeded-'))
		{
			return 'limit';
		}

		return in_array($reason, self::values('reason'), true) ? $reason : 'system';
	}

	/**
	 * Unknown kind is reserved for a refusal before resolving the template and exposes no origin.
	 *
	 * @param string $kind
	 * @param string $originCode
	 * @return bool
	 */
	public static function isConnectKind(string $kind, string $originCode): bool
	{
		return in_array($kind, self::values('kind'), true) && ($kind !== 'unknown' || $originCode === '');
	}

	/**
	 * Returns the run type of the original trigger code without reading a template or loading an activity.
	 * A manual start is told by the suffix: CBPManualStartTrigger and all its heirs end their codes with it.
	 *
	 * @param string $trigger
	 * @return string
	 */
	public static function runType(string $trigger): string
	{
		return match ($trigger)
		{
			'AiAgentStartTrigger' => 'setup',
			'AiAgentRestartTrigger' => 'restart',
			'ScheduledTrigger' => 'schedule',
			'ImBotNewMessageTrigger', 'ImOpenLinesBotNewMessageTrigger' => 'message',
			default => str_ends_with($trigger, 'ManualStartTrigger') ? 'user' : 'module',
		};
	}
}
