<?php

declare(strict_types=1);

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanConditions;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanTrigger;
use Bitrix\Bizproc\Internal\Service\RunScan\RunScanSettings;
use Bitrix\Bizproc\Internal\Service\RunScan\TaskUnanswered\TaskUnansweredScanSource;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessTaskUnansweredTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ProcessControl\BaseProcessControlTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEventKind;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

/**
 * The node «Задание без ответа» ({@see ProcessTaskUnansweredTrigger}): starts the handler once per task of a source
 * template that has stayed running for N since its creation. The firings are found by the run scanner
 * ({@see TaskUnansweredScanSource}), not by an event of the engine; N is a part of the rules of the node, so the
 * counting of its subscription restarts when it changes.
 */
class CBPProcessTaskUnansweredTrigger extends BaseProcessControlTrigger implements RunScanTrigger
{
	private const DEFAULT_THRESHOLD = 1;
	private const DEFAULT_THRESHOLD_UNIT = RunScanConditions::UNIT_HOURS;

	private const TEST_TASK_ID = 1;

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties[ProcessTaskUnansweredTrigger::PROPERTY_THRESHOLD] = self::DEFAULT_THRESHOLD;
		$this->arProperties[ProcessTaskUnansweredTrigger::PROPERTY_THRESHOLD_UNIT] = self::DEFAULT_THRESHOLD_UNIT;
		foreach (self::getOwnReturn() as $fieldName => $field)
		{
			$this->arProperties[$fieldName] = null;
			$this->setPropertiesTypes([$fieldName => $field]);
		}
	}

	public static function getEventKind(): ProcessControlEventKind
	{
		return ProcessControlEventKind::TaskUnanswered;
	}

	public static function getRunScanSourceClass(): string
	{
		return TaskUnansweredScanSource::class;
	}

	/**
	 * The minimum of N is checked at the publication only: a node published before the minimum was raised keeps
	 * its subscription.
	 *
	 * @throws ArgumentException the rules carry no readable N
	 */
	public static function getRunScanConditions(array $applyRules): RunScanConditions
	{
		$properties =
			is_array($applyRules['Properties'] ?? null)
				? $applyRules['Properties']
				: $applyRules
		;

		$value = $properties[ProcessTaskUnansweredTrigger::PROPERTY_THRESHOLD] ?? null;
		$unit = $properties[ProcessTaskUnansweredTrigger::PROPERTY_THRESHOLD_UNIT] ?? null;
		$errors = array_diff(
			RunScanConditions::validateThreshold($value, $unit),
			[RunScanConditions::ERROR_BELOW_MINIMUM],
		);
		if ($errors !== [])
		{
			throw new ArgumentException(
				'The threshold of the node is not readable: ' . implode(', ', $errors),
				ProcessTaskUnansweredTrigger::PROPERTY_THRESHOLD,
			);
		}

		return new RunScanConditions(RunScanConditions::toSeconds((int)$value, (string)$unit), []);
	}

	/**
	 * The own fields of the node, for the RETURN of the description and the types of the properties. The users
	 * are required: a test run has no task to read them from, so its form asks for them.
	 *
	 * @return array<string, array>
	 */
	public static function getOwnReturn(): array
	{
		return [
			ProcessTaskUnansweredTrigger::FIELD_TASK_ID => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_TASK_UNANSWERED_TRIGGER_FIELD_TASK_ID'),
				'Type' => FieldType::INT,
			],
			ProcessTaskUnansweredTrigger::FIELD_TASK_NAME => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_TASK_UNANSWERED_TRIGGER_FIELD_TASK_NAME'),
				'Type' => FieldType::STRING,
			],
			ProcessTaskUnansweredTrigger::FIELD_TASK_URL => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_TASK_UNANSWERED_TRIGGER_FIELD_TASK_URL'),
				'Type' => FieldType::STRING,
			],
			ProcessTaskUnansweredTrigger::FIELD_TASK_CREATED_AT => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_TASK_UNANSWERED_TRIGGER_FIELD_TASK_CREATED_AT'),
				'Type' => FieldType::DATETIME,
			],
			ProcessTaskUnansweredTrigger::FIELD_TASK_EXECUTORS => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_TASK_UNANSWERED_TRIGGER_FIELD_TASK_EXECUTORS'),
				'Type' => FieldType::USER,
				'Multiple' => true,
				'Required' => true,
			],
			ProcessTaskUnansweredTrigger::FIELD_TASK_NOT_ANSWERED => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_TASK_UNANSWERED_TRIGGER_FIELD_TASK_NOT_ANSWERED'),
				'Type' => FieldType::USER,
				'Multiple' => true,
				'Required' => true,
			],
		];
	}

	protected static function getOwnPropertiesMap(array $documentType, array $context = []): array
	{
		return [
			ProcessTaskUnansweredTrigger::PROPERTY_THRESHOLD => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_TASK_UNANSWERED_TRIGGER_PROPERTY_THRESHOLD'),
				'FieldName' => ProcessTaskUnansweredTrigger::PROPERTY_THRESHOLD,
				'Type' => FieldType::INT,
				'Required' => true,
				'Default' => self::DEFAULT_THRESHOLD,
			],
			ProcessTaskUnansweredTrigger::PROPERTY_THRESHOLD_UNIT => [
				'Name' => (string)Loc::getMessage('BIZPROC_PROCESS_TASK_UNANSWERED_TRIGGER_PROPERTY_THRESHOLD_UNIT'),
				'FieldName' => ProcessTaskUnansweredTrigger::PROPERTY_THRESHOLD_UNIT,
				'Type' => FieldType::SELECT,
				'Required' => true,
				'Options' => [
					RunScanConditions::UNIT_MINUTES
						=> (string)Loc::getMessage('BIZPROC_PROCESS_TASK_UNANSWERED_TRIGGER_UNIT_MINUTES'),
					RunScanConditions::UNIT_HOURS
						=> (string)Loc::getMessage('BIZPROC_PROCESS_TASK_UNANSWERED_TRIGGER_UNIT_HOURS'),
					RunScanConditions::UNIT_DAYS
						=> (string)Loc::getMessage('BIZPROC_PROCESS_TASK_UNANSWERED_TRIGGER_UNIT_DAYS'),
				],
				'Default' => self::DEFAULT_THRESHOLD_UNIT,
			],
		];
	}

	protected static function validateOwnProperties(array $properties, ?\CBPWorkflowTemplateUser $user): array
	{
		$codes = RunScanConditions::validateThreshold(
			$properties[ProcessTaskUnansweredTrigger::PROPERTY_THRESHOLD] ?? null,
			$properties[ProcessTaskUnansweredTrigger::PROPERTY_THRESHOLD_UNIT] ?? null,
		);

		$errors = [];
		foreach ($codes as $code)
		{
			$parameter =
				$code === RunScanConditions::ERROR_UNKNOWN_UNIT
					? ProcessTaskUnansweredTrigger::PROPERTY_THRESHOLD_UNIT
					: ProcessTaskUnansweredTrigger::PROPERTY_THRESHOLD
			;
			$errors[] = [
				'code' => $code,
				'parameter' => $parameter,
				'message' => self::getThresholdErrorMessage($code),
			];
		}

		return $errors;
	}

	protected function applyOwnEventData(array $eventData): void
	{
		$taskId = (int)($eventData[ProcessTaskUnansweredTrigger::FIELD_TASK_ID] ?? 0);

		$this->arProperties[ProcessTaskUnansweredTrigger::FIELD_TASK_ID] = $taskId > 0 ? $taskId : null;
		$this->arProperties[ProcessTaskUnansweredTrigger::FIELD_TASK_NAME]
			= (string)($eventData[ProcessTaskUnansweredTrigger::FIELD_TASK_NAME] ?? '');
		$this->arProperties[ProcessTaskUnansweredTrigger::FIELD_TASK_URL] = self::buildTaskUrl($taskId);
		$this->arProperties[ProcessTaskUnansweredTrigger::FIELD_TASK_CREATED_AT]
			= self::toDateTime($eventData[ProcessTaskUnansweredTrigger::FIELD_TASK_CREATED_AT] ?? null);
		$this->arProperties[ProcessTaskUnansweredTrigger::FIELD_TASK_EXECUTORS]
			= self::toUsers($eventData[ProcessTaskUnansweredTrigger::FIELD_TASK_EXECUTORS] ?? null);
		$this->arProperties[ProcessTaskUnansweredTrigger::FIELD_TASK_NOT_ANSWERED]
			= self::toUsers($eventData[ProcessTaskUnansweredTrigger::FIELD_TASK_NOT_ANSWERED] ?? null);
	}

	/**
	 * The users are left out: the form of the test run asks for them (they are required).
	 */
	protected static function getOwnTestRunValues(): array
	{
		$createdAt = DateTime::createFromTimestamp(time() - (new RunScanSettings())->getMinThresholdSeconds());

		return [
			ProcessTaskUnansweredTrigger::FIELD_TASK_ID => self::TEST_TASK_ID,
			ProcessTaskUnansweredTrigger::FIELD_TASK_NAME
				=> (string)Loc::getMessage('BIZPROC_PROCESS_TASK_UNANSWERED_TRIGGER_TEST_TASK_NAME'),
			ProcessTaskUnansweredTrigger::FIELD_TASK_URL => self::buildTaskUrl(self::TEST_TASK_ID),
			ProcessTaskUnansweredTrigger::FIELD_TASK_CREATED_AT => $createdAt,
		];
	}

	private static function getThresholdErrorMessage(string $code): string
	{
		return (string)match ($code)
		{
			RunScanConditions::ERROR_NOT_INTEGER
				=> Loc::getMessage('BIZPROC_PROCESS_TASK_UNANSWERED_TRIGGER_ERROR_THRESHOLD_NOT_INTEGER'),
			RunScanConditions::ERROR_OUT_OF_RANGE
				=> Loc::getMessage(
					'BIZPROC_PROCESS_TASK_UNANSWERED_TRIGGER_ERROR_THRESHOLD_OUT_OF_RANGE',
					['#MIN#' => RunScanConditions::MIN_VALUE, '#MAX#' => RunScanConditions::MAX_VALUE],
				),
			RunScanConditions::ERROR_UNKNOWN_UNIT
				=> Loc::getMessage('BIZPROC_PROCESS_TASK_UNANSWERED_TRIGGER_ERROR_THRESHOLD_UNKNOWN_UNIT'),
			RunScanConditions::ERROR_BELOW_MINIMUM
				=> Loc::getMessage(
					'BIZPROC_PROCESS_TASK_UNANSWERED_TRIGGER_ERROR_THRESHOLD_BELOW_MINIMUM',
					['#MINIMUM#' => self::formatMinimum()],
				),
			default => $code,
		};
	}

	private static function formatMinimum(): string
	{
		return trim(\CBPHelper::formatTimePeriod((new RunScanSettings())->getMinThresholdSeconds()));
	}

	/**
	 * The link is built on the hit of the handler, with the host of the portal, as the link of the run is.
	 */
	private static function buildTaskUrl(int $taskId): string
	{
		if ($taskId <= 0)
		{
			return '';
		}

		return
			UrlManager::getInstance()->getHostUrl()
			. sprintf(ProcessTaskUnansweredTrigger::TASK_URL_TEMPLATE, $taskId)
		;
	}

	/**
	 * The moment comes as a Unix timestamp, the way the base hands its moments to the node.
	 */
	private static function toDateTime(mixed $value): ?DateTime
	{
		if ($value instanceof DateTime)
		{
			return $value;
		}

		$timestamp = filter_var($value, FILTER_VALIDATE_INT);

		return $timestamp !== false && $timestamp > 0 ? DateTime::createFromTimestamp($timestamp) : null;
	}

	/**
	 * @return list<string> the users as values of the user field, in the order of the payload
	 */
	private static function toUsers(mixed $value): array
	{
		$users = [];
		foreach (is_array($value) ? $value : [] as $userId)
		{
			$userId = filter_var($userId, FILTER_VALIDATE_INT);
			if ($userId !== false && $userId > 0)
			{
				$users[] = 'user_' . $userId;
			}
		}

		return $users;
	}
}
