<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Debugger;

use Bitrix\Bizproc\Internal\Entity\Debugger\TraceType;
use Bitrix\Main\Localization\Loc;

/**
 * The only source of the messages of the compact debug trace. A message is chosen by the key of the trace and by
 * the codes of its context; the values of the context are put into an ordinary message only where the phrase has
 * a place for them, a protected message never carries any.
 */
final class TraceMessageCatalog
{
	public const ERROR_CODE_START_FAILED = 'start_failed';
	public const ERROR_CODE_NODE_FAILED = 'node_failed';
	public const ERROR_CODE_PROCESS_FAILED = 'process_failed';

	public const ERROR_CODE_RUNTIME_EXCEPTION = 'runtime_exception';
	public const ERROR_CODE_EXCEPTION = 'exception';

	private const STATES = ['planned', 'started', 'resumed', 'suspended', 'completed', 'stopped'];
	private const RESULTS = ['succeeded', 'canceled', 'faulted'];
	private const SKIP_REASONS = [
		'deactivated',
		'unresolved_document',
		'condition',
		'test_run_side_effect',
		'test_run_pin',
	];

	public static function forTrace(TraceType $type, string $key, array $context, bool $protected = false): string
	{
		Loc::loadMessages(__FILE__);

		if ($type === TraceType::Error)
		{
			return self::errorMessage($key, $context, $protected);
		}

		return match ($key)
		{
			'CBPWorkflow::stateChanged' => self::stateMessage($context),
			'CBPWorkflow::executeActivity' => self::startMessage($context, $protected),
			'CBPWorkflow::closeActivity' => self::outcomeMessage($context, $protected),
			'CBPWorkflow::skipActivity' => self::skipMessage((string)($context['reason'] ?? '')),
			'CBPWorkflow::testRunDecision' => self::decisionMessage($context),
			'CBPWorkflow::sendExternalEvent' => self::eventMessage('EVENT_RECEIVED', $context, $protected),
			'CBPWorkflow::externalEventUnhandled' => self::eventMessage('EVENT_UNHANDLED', $context, $protected),
			default => self::message('UNKNOWN'),
		};
	}

	/**
	 * The phrase of a skip reason, shared by the tracking journal and the debug trace. A reason without a phrase of
	 * its own gives an empty note: the journal keeps the record, and nothing claims the node has run.
	 */
	public static function skipReason(string $reason): string
	{
		Loc::loadMessages(__FILE__);

		if (!in_array($reason, self::SKIP_REASONS, true))
		{
			return '';
		}

		return Loc::getMessage('BPCGWF_SKIP_NOTE_' . strtoupper($reason)) ?? '';
	}

	/** A closed mapping: neither the class nor the text of the exception gets into the trace. */
	public static function exceptionErrorCode(\Throwable $exception): string
	{
		return $exception::class === \RuntimeException::class
			? self::ERROR_CODE_RUNTIME_EXCEPTION
			: self::ERROR_CODE_EXCEPTION
		;
	}

	private static function errorMessage(string $key, array $context, bool $protected): string
	{
		if ($protected)
		{
			return self::message('ERROR');
		}

		$errorCode = $context['error_code'] ?? null;
		if (in_array($errorCode, [
			self::ERROR_CODE_START_FAILED, self::ERROR_CODE_NODE_FAILED, self::ERROR_CODE_PROCESS_FAILED,
		], true))
		{
			return self::message(strtoupper($errorCode));
		}
		if ($errorCode === self::ERROR_CODE_RUNTIME_EXCEPTION)
		{
			return self::message('RUNTIME_EXCEPTION_ERROR');
		}
		if ($errorCode === self::ERROR_CODE_EXCEPTION)
		{
			return self::message('EXCEPTION_ERROR');
		}

		return match (true)
		{
			$key === 'CBPTrackingService::write' => self::message('TRACKING_ERROR'),
			$key === 'CBPWorkflow::invalidActivityState' => self::message('INVALID_STATE_ERROR'),
			isset($context['name']) => self::message('NODE_ERROR'),
			default => self::message('ERROR'),
		};
	}

	private static function stateMessage(array $context): string
	{
		$state = $context['state'] ?? null;

		return self::message(
			in_array($state, self::STATES, true) ? 'STATE_' . strtoupper($state) : 'STATE_UNKNOWN',
		);
	}

	private static function startMessage(array $context, bool $protected): string
	{
		$label = $protected ? '' : self::nodeLabel($context);
		if ($label === '')
		{
			return self::message('NODE_START');
		}

		$replacements = ['#TITLE#' => $label];
		$variant = 'NODE_START_NAMED';
		if (self::isFilled($context['input_port'] ?? null))
		{
			$variant .= '_PORT';
			$replacements['#PORT#'] = (string)$context['input_port'];
		}
		if (self::isFilled($context['parent_name'] ?? null))
		{
			$variant .= '_PARENT';
			$replacements['#PARENT#'] = (string)$context['parent_name'];
		}

		return self::message($variant, $replacements);
	}

	private static function outcomeMessage(array $context, bool $protected): string
	{
		$result = $context['result'] ?? null;
		$variant = in_array($result, self::RESULTS, true) ? 'NODE_' . strtoupper($result) : 'NODE_CLOSED';
		$label = $protected ? '' : self::nodeLabel($context);
		if ($label === '')
		{
			return self::message($variant);
		}

		$replacements = ['#TITLE#' => $label];
		$variant .= '_NAMED';
		if (is_int($context['output_port'] ?? null))
		{
			$variant .= '_PORT';
			$replacements['#PORT#'] = (string)$context['output_port'];
		}

		return self::message($variant, $replacements);
	}

	private static function skipMessage(string $reason): string
	{
		$message = self::skipReason($reason);

		return $message !== '' ? $message : self::message('SKIP_UNKNOWN');
	}

	private static function decisionMessage(array $context): string
	{
		if (($context['decision'] ?? null) === 'substituted')
		{
			return Loc::getMessage('BPCGWF_TEST_RUN_NOTE_SUBSTITUTED') ?? '';
		}

		return self::skipMessage('test_run_side_effect');
	}

	private static function eventMessage(string $variant, array $context, bool $protected): string
	{
		$eventName = $context['event_name'] ?? null;
		if ($protected || !is_string($eventName) || $eventName === '')
		{
			return self::message($variant);
		}

		return self::message($variant . '_NAMED', ['#EVENT#' => $eventName]);
	}

	private static function nodeLabel(array $context): string
	{
		foreach (['title', 'name', 'type'] as $field)
		{
			if (is_string($context[$field] ?? null) && $context[$field] !== '')
			{
				return $context[$field];
			}
		}

		return '';
	}

	private static function isFilled(mixed $value): bool
	{
		return (is_int($value) || is_string($value)) && $value !== '';
	}

	private static function message(string $variant, array $replacements = []): string
	{
		return Loc::getMessage('BIZPROC_TRACE_' . $variant, $replacements) ?? '';
	}
}
