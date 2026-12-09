<?php

declare(strict_types=1);

use Bitrix\Bizproc\Activity\Trigger\TriggerParameters;
use Bitrix\Bizproc\Error;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessStoppedTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ProcessControl\BaseProcessControlTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEvent;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEventKind;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowFinishReason;
use Bitrix\Bizproc\Result;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

/**
 * The node «Процесс остановлен»: starts the handler when a run of a source template is stopped not by an error,
 * the reason being one of the selected ones and, for a stop by hand, the one who stopped it being one of the selected
 * users.
 *
 * One rule decides for the prefilter ({@see self::matchesEvent()}) and for the own rules
 * ({@see self::checkOwnApplyRules()}); the prefilter reads only the properties and the event, so it skips what it
 * cannot judge without queries: an unknown outcome and «Кто остановил» of anything but users.
 */
class CBPProcessStoppedTrigger extends BaseProcessControlTrigger
{
	public const ERROR_NOT_STOPPED = 'process_stopped_not_stopped';
	public const ERROR_REASON_NOT_SELECTED = 'process_stopped_reason_not_selected';
	public const ERROR_STOPPED_BY_NOT_SELECTED = 'process_stopped_by_not_selected';

	private const ERROR_REASONS_EMPTY = 'process_stopped_reasons_empty';

	private const EXPLICIT_USER_PATTERN = '/^user_([0-9]+)$/D';

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties[ProcessStoppedTrigger::PROPERTY_STOP_REASONS]
			= ProcessStoppedTrigger::getDefaultStopReasons();
		$this->arProperties[ProcessStoppedTrigger::PROPERTY_STOPPED_BY_USERS] = [];
		foreach (self::getOwnReturn() as $fieldName => $field)
		{
			$this->arProperties[$fieldName] = null;
			$this->setPropertiesTypes([$fieldName => $field]);
		}
	}

	public static function getEventKind(): ProcessControlEventKind
	{
		return ProcessControlEventKind::RunFinished;
	}

	/**
	 * The own fields of the node, for the RETURN of the description and the types of the properties.
	 *
	 * @return array<string, array>
	 */
	public static function getOwnReturn(): array
	{
		return [
			ProcessStoppedTrigger::FIELD_STOP_REASON => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_STOPPED_TRIGGER_FIELD_STOP_REASON'),
				'Type' => FieldType::SELECT,
				'Options' => self::getStopReasonOptions(),
			],
			ProcessStoppedTrigger::FIELD_STOP_REASON_NAME => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_STOPPED_TRIGGER_FIELD_STOP_REASON_NAME'),
				'Type' => FieldType::STRING,
			],
			ProcessStoppedTrigger::FIELD_STOPPED_BY => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_STOPPED_TRIGGER_FIELD_STOPPED_BY'),
				'Type' => FieldType::USER,
			],
			ProcessStoppedTrigger::FIELD_STATE_TITLE => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_STOPPED_TRIGGER_FIELD_STATE_TITLE'),
				'Type' => FieldType::STRING,
			],
		];
	}

	/**
	 * The reason of a stop of the run: null when the run was not stopped (its status is not «Terminated», it ended
	 * by an error or by a completion, the reason is unknown); a stop by hand without a user is a system one.
	 */
	public static function resolveStopReason(int $status, mixed $outcome): ?WorkflowFinishReason
	{
		if ($status !== \CBPWorkflowStatus::Terminated || !is_array($outcome))
		{
			return null;
		}

		$reason = self::readReason($outcome);
		if ($reason === null || $reason === WorkflowFinishReason::Error || $reason === WorkflowFinishReason::Completed)
		{
			return null;
		}

		if ($reason === WorkflowFinishReason::Manual && self::readStoppedByUserId($outcome) <= 0)
		{
			return WorkflowFinishReason::System;
		}

		return $reason;
	}

	/**
	 * The prefilter of the published node by the rule of {@see self::checkOwnApplyRules()}. An event without a run,
	 * an outcome or a known reason is kept: the own rules refuse it later, with an entry. «Кто остановил» is checked
	 * here only when it lists users alone; departments, groups and expressions are expanded by the own rules.
	 */
	public static function matchesEvent(array $properties, ProcessControlEvent $event): bool
	{
		$outcome = $event->payload[ProcessControlTrigger::PAYLOAD_OUTCOME] ?? null;
		if ($event->run === null || !is_array($outcome) || self::readReason($outcome) === null)
		{
			return true;
		}

		$reason = self::resolveStopReason($event->run->status, $outcome);
		if ($reason === null)
		{
			return false;
		}

		$selectedReasons
			= array_key_exists(ProcessStoppedTrigger::PROPERTY_STOP_REASONS, $properties)
				? self::normalizeValues($properties[ProcessStoppedTrigger::PROPERTY_STOP_REASONS])
				: ProcessStoppedTrigger::getDefaultStopReasons()
		;
		$stoppedBy = self::normalizeStoppedBy($properties[ProcessStoppedTrigger::PROPERTY_STOPPED_BY_USERS] ?? []);
		$stoppedByUserIds = $stoppedBy === null ? null : self::findExplicitUserIds($stoppedBy);

		return self::findRefusal($reason, $outcome, $selectedReasons, $stoppedByUserIds) === null;
	}

	protected static function getOwnPropertiesMap(array $documentType, array $context = []): array
	{
		return [
			ProcessStoppedTrigger::PROPERTY_STOP_REASONS => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_STOPPED_TRIGGER_PROPERTY_STOP_REASONS'),
				'FieldName' => ProcessStoppedTrigger::PROPERTY_STOP_REASONS,
				'Type' => FieldType::SELECT,
				'Required' => true,
				'Multiple' => true,
				'Options' => self::getStopReasonOptions(),
				'Default' => ProcessStoppedTrigger::getDefaultStopReasons(),
			],
			ProcessStoppedTrigger::PROPERTY_STOPPED_BY_USERS => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_STOPPED_TRIGGER_PROPERTY_STOPPED_BY_USERS'),
				'FieldName' => ProcessStoppedTrigger::PROPERTY_STOPPED_BY_USERS,
				'Type' => FieldType::USER,
				'Required' => false,
				'Multiple' => true,
			],
		];
	}

	protected static function validateOwnProperties(array $properties, ?CBPWorkflowTemplateUser $user): array
	{
		$selected = self::normalizeValues($properties[ProcessStoppedTrigger::PROPERTY_STOP_REASONS] ?? []);
		if (array_intersect($selected, ProcessStoppedTrigger::getStopReasons()) !== [])
		{
			return [];
		}

		return [
			[
				'code' => self::ERROR_REASONS_EMPTY,
				'parameter' => ProcessStoppedTrigger::PROPERTY_STOP_REASONS,
				'message' => (string)Loc::getMessage('BIZPROC_PROCESS_STOPPED_TRIGGER_ERROR_REASONS_EMPTY'),
			],
		];
	}

	/**
	 * The final check: the users of «Кто остановил» are expanded here, and only for a stop by hand.
	 */
	protected function checkOwnApplyRules(TriggerParameters $parameters): Result
	{
		$outcome = $parameters->get(ProcessControlTrigger::PAYLOAD_OUTCOME);
		$reason = self::resolveStopReason(
			(int)$parameters->get(ProcessControlTrigger::FIELD_WORKFLOW_STATUS),
			$outcome,
		);
		if ($reason === null)
		{
			return Result::createError(new Error('the run was not stopped', self::ERROR_NOT_STOPPED));
		}

		$stoppedByUserIds = null;
		$stoppedBy = $this->arProperties[ProcessStoppedTrigger::PROPERTY_STOPPED_BY_USERS] ?? [];
		if ($reason === WorkflowFinishReason::Manual && self::normalizeStoppedBy($stoppedBy) !== null)
		{
			$resolved = self::normalizeStoppedBy($this->{ProcessStoppedTrigger::PROPERTY_STOPPED_BY_USERS}) ?? [];
			$stoppedByUserIds = array_map(
				'intval',
				$resolved === [] ? [] : (array)CBPHelper::extractUsers($resolved, $this->getDocumentId()),
			);
		}

		$refusal = self::findRefusal(
			$reason,
			$outcome,
			self::normalizeValues($this->arProperties[ProcessStoppedTrigger::PROPERTY_STOP_REASONS] ?? []),
			$stoppedByUserIds,
		);

		return match ($refusal)
		{
			null => Result::createOk(),
			self::ERROR_REASON_NOT_SELECTED
				=> Result::createError(new Error('the reason of the stop is not selected', $refusal)),
			default => Result::createError(new Error('the one who stopped the run is not selected', $refusal)),
		};
	}

	protected function applyOwnEventData(array $eventData): void
	{
		$outcome = $eventData[ProcessControlTrigger::PAYLOAD_OUTCOME] ?? null;
		$reason = self::resolveStopReason(
			(int)($eventData[ProcessControlTrigger::FIELD_WORKFLOW_STATUS] ?? 0),
			$outcome,
		);

		$stoppedBy = null;
		if ($reason === WorkflowFinishReason::Manual)
		{
			$stoppedBy = 'user_' . self::readStoppedByUserId($outcome);
		}

		$stateTitle = '';
		if ($reason === WorkflowFinishReason::TerminateNode)
		{
			$stateTitle = (string)($outcome['stateTitle'] ?? '');
		}

		$this->arProperties[ProcessStoppedTrigger::FIELD_STOP_REASON] = $reason?->value;
		$this->arProperties[ProcessStoppedTrigger::FIELD_STOP_REASON_NAME]
			= $reason !== null ? self::getStopReasonName($reason) : '';
		$this->arProperties[ProcessStoppedTrigger::FIELD_STOPPED_BY] = $stoppedBy;
		$this->arProperties[ProcessStoppedTrigger::FIELD_STATE_TITLE] = $stateTitle;
	}

	/**
	 * A stop by hand by the one who tests; the base does not pass him yet, then the current user is him.
	 */
	protected static function getOwnTestRunValues(int $userId = 0): array
	{
		$userId = $userId > 0 ? $userId : (int)CurrentUser::get()->getId();

		return [
			ProcessStoppedTrigger::FIELD_STOP_REASON => WorkflowFinishReason::Manual->value,
			ProcessStoppedTrigger::FIELD_STOP_REASON_NAME => self::getStopReasonName(WorkflowFinishReason::Manual),
			ProcessStoppedTrigger::FIELD_STOPPED_BY => $userId > 0 ? 'user_' . $userId : null,
			ProcessStoppedTrigger::FIELD_STATE_TITLE
				=> (string)Loc::getMessage('BIZPROC_PROCESS_STOPPED_TRIGGER_TEST_STATE_TITLE'),
		];
	}

	/**
	 * The step of the rule after the reason is resolved: the reason must be selected, and a stop by hand must be made
	 * by one of the users of «Кто остановил», when they are given.
	 *
	 * @param list<string> $selectedReasons
	 * @param list<int>|null $stoppedByUserIds null - the users are not checked
	 * @return string|null the code of the refusal, null - the stop matches
	 */
	private static function findRefusal(
		WorkflowFinishReason $reason,
		array $outcome,
		array $selectedReasons,
		?array $stoppedByUserIds,
	): ?string
	{
		if (!in_array($reason->value, $selectedReasons, true))
		{
			return self::ERROR_REASON_NOT_SELECTED;
		}

		if (
			$reason === WorkflowFinishReason::Manual
			&& $stoppedByUserIds !== null
			&& !in_array(self::readStoppedByUserId($outcome), $stoppedByUserIds, true)
		)
		{
			return self::ERROR_STOPPED_BY_NOT_SELECTED;
		}

		return null;
	}

	/**
	 * @param list<string> $values
	 * @return list<int>|null the ids of the users, null - the list has anything but explicit users
	 */
	private static function findExplicitUserIds(array $values): ?array
	{
		$userIds = [];
		foreach ($values as $value)
		{
			if (preg_match(self::EXPLICIT_USER_PATTERN, $value, $matches) !== 1)
			{
				return null;
			}
			$userIds[] = (int)$matches[1];
		}

		return $userIds;
	}

	private static function readReason(array $outcome): ?WorkflowFinishReason
	{
		$reason = $outcome['reason'] ?? null;

		return is_string($reason) ? WorkflowFinishReason::tryFrom($reason) : null;
	}

	private static function readStoppedByUserId(array $outcome): int
	{
		return (int)($outcome['stoppedByUserId'] ?? 0);
	}

	/**
	 * @return list<string> the non-empty strings of a single value or of a list
	 */
	private static function normalizeValues(mixed $value): array
	{
		$values = is_array($value) ? $value : [$value];

		return array_values(array_filter($values, static fn(mixed $item): bool => is_string($item) && $item !== ''));
	}

	/**
	 * A numeric id is the id of a user, as a template saved outside the designer may keep it. A value that is set but
	 * gives no user code is kept as set: the filter then refuses every stop by hand instead of being dropped.
	 *
	 * @return list<string>|null the codes of «Кто остановил», null - nobody is set
	 */
	private static function normalizeStoppedBy(mixed $value): ?array
	{
		$isSet = false;
		$codes = [];
		foreach (is_array($value) ? $value : [$value] as $item)
		{
			if ($item === null || $item === '' || $item === [])
			{
				continue;
			}

			$isSet = true;
			if (is_int($item) || (is_string($item) && preg_match('/^[0-9]+$/D', $item) === 1))
			{
				if ((int)$item > 0)
				{
					$codes[] = 'user_' . (int)$item;
				}
			}
			elseif (is_string($item))
			{
				$codes[] = $item;
			}
		}

		return $isSet ? $codes : null;
	}

	/**
	 * @return array<string, string>
	 */
	private static function getStopReasonOptions(): array
	{
		$options = [];
		foreach (ProcessStoppedTrigger::getStopReasons() as $code)
		{
			$options[$code] = self::getStopReasonName(WorkflowFinishReason::from($code));
		}

		return $options;
	}

	private static function getStopReasonName(WorkflowFinishReason $reason): string
	{
		return (string)match ($reason)
		{
			WorkflowFinishReason::Manual => Loc::getMessage('BIZPROC_PROCESS_STOPPED_TRIGGER_REASON_MANUAL'),
			WorkflowFinishReason::TerminateNode
				=> Loc::getMessage('BIZPROC_PROCESS_STOPPED_TRIGGER_REASON_TERMINATE_NODE'),
			WorkflowFinishReason::DocumentDeleted
				=> Loc::getMessage('BIZPROC_PROCESS_STOPPED_TRIGGER_REASON_DOCUMENT_DELETED'),
			WorkflowFinishReason::Publication => Loc::getMessage('BIZPROC_PROCESS_STOPPED_TRIGGER_REASON_PUBLICATION'),
			WorkflowFinishReason::System => Loc::getMessage('BIZPROC_PROCESS_STOPPED_TRIGGER_REASON_SYSTEM'),
			default => '',
		};
	}
}
