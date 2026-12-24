<?php

use Bitrix\Main\Localization\Loc;
use Bitrix\Bizproc\Activity\Enum\ResumeWorkflowQueue;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Public\Entity\Document\Workflow;
use Bitrix\Bizproc\Service\RestrictedTracking;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Public\Activity\Interface\HistorySettingTitlesProvider;

class CBPDelayActivity extends CBPActivity implements
	IBPEventActivity,
	IBPActivityExternalEventListener,
	IBPActivityDebugEventListener,
	IBPEventDrivenActivity,
	IBPConfigurableActivity,
	HistorySettingTitlesProvider
{
	private const DURATION_TYPES = ['s', 'm', 'h', 'd'];

	private $subscriptionId = 0;
	private $isInEventActivityMode = false;

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = [
			'Title' => '',
			'TimeoutDuration' => null,
			'TimeoutDurationType' => 's',
			'TimeoutTime' => null,
			'TimeoutTimeIsLocal' => 'N',
			'WriteToLog' => 'N',
		];
	}

	public static function getHistorySettingTitles(): array
	{
		Loc::loadMessages(__DIR__ . '/properties_dialog.php');

		return [
			'TimeoutDuration' => Loc::getMessage('CPAD_DP_TIME') ?? '',
			'TimeoutDurationType' => [
				'Name' => Loc::getMessage('CPAD_DP_TIME') ?? '',
				'Type' => FieldType::SELECT,
				'Options' => [
					's' => Loc::getMessage('CPAD_DP_TIME_S') ?? '',
					'm' => Loc::getMessage('CPAD_DP_TIME_M') ?? '',
					'h' => Loc::getMessage('CPAD_DP_TIME_H') ?? '',
					'd' => Loc::getMessage('CPAD_DP_TIME_D') ?? '',
				],
			],
			'TimeoutTime' => Loc::getMessage('CPAD_DP_TIME1') ?? '',
			'TimeoutTimeIsLocal' => [
				'Name' => Loc::getMessage('CPAD_DP_TIME_LOCAL') ?? '',
				'Type' => FieldType::BOOL,
			],
			'WriteToLog' => [
				'Name' => Loc::getMessage('CPAD_DP_WRITE_TO_LOG') ?? '',
				'Type' => FieldType::BOOL,
			],
		];
	}

	public function cancel()
	{
		if (!$this->isInEventActivityMode)
		{
			$this->Unsubscribe($this);
		}

		return CBPActivityExecutionStatus::Closed;
	}

	public function execute()
	{
		if ($this->isInEventActivityMode)
		{
			return CBPActivityExecutionStatus::Closed;
		}

		$result = $this->Subscribe($this);
		$this->isInEventActivityMode = false;

		return $result ? CBPActivityExecutionStatus::Executing : CBPActivityExecutionStatus::Closed;
	}

	public function Subscribe(IBPActivityExternalEventListener $eventHandler)
	{
		$this->isInEventActivityMode = true;

		$delayIntervalProperties = [
			'TimeoutDuration' => $this->getRawProperty('TimeoutDuration'),
			'TimeoutDurationType' => $this->getRawProperty('TimeoutDurationType'),
			'TimeoutTime' => $this->getRawProperty('TimeoutTime'),
			'TimeoutTimeIsLocal' => $this->getRawProperty('TimeoutTimeIsLocal'),
			'Sort' => $this->getRawProperty('Sort'),
		];

		$timeoutDuration = $this->parseValue($delayIntervalProperties['TimeoutDuration']);
		$timeoutTime = $this->parseValue($delayIntervalProperties['TimeoutTime']);

		if (is_array($timeoutTime)) //if multiple value
		{
			$timeoutTime = reset($timeoutTime);
		}

		$nowTime = time();
		$timeoutDurationValue = 0;
		if ($timeoutDuration != null)
		{
			$timeoutDurationValue = $this->CalculateTimeoutDuration();
			$expiresAt = $nowTime + $timeoutDurationValue;
		}
		elseif ($timeoutTime != null)
		{
			$timeoutTime = $this->timeoutTimeToTimestamp($timeoutTime, $delayIntervalProperties);
			$expiresAt = $timeoutTime;
			$timeoutDurationValue = $timeoutTime - $nowTime;
		}
		else
		{
			$expiresAt = $nowTime;
		}

		if ($this->workflow->isDebug())
		{
			$this->writeToTrackingService(
				$this->getDelayAutomationTrack($delayIntervalProperties),
				0,
				CBPTrackingType::DebugAutomation
			);
		}

		if ($eventHandler === $this && $expiresAt <= $nowTime + 1) //now + 1 second
		{
			if (!$this->isPropertyExists('WaitWorkDayUser'))
			{
				$this->logMessage(GetMessage('BPDA_TRACK3'));
			}

			return false;
		}

		$schedulerService = $this->workflow->getSchedulerService();
		if ($schedulerService->useMessengerTransport())
		{
			$schedulerService->sendResumeWorkflowMessage(
				$this->workflow->getInstanceId(),
				$this->name,
				(int)$timeoutDurationValue,
				ResumeWorkflowQueue::Delay,
				['SchedulerService' => 'OnAgent'],
			);
		}
		else
		{
			$this->subscriptionId = $schedulerService->subscribeOnTime(
				$this->workflow->getInstanceId(),
				$this->name,
				$expiresAt
			);

			if (!$this->subscriptionId)
			{
				throw new Exception(GetMessage('BPDA_SUBSCRIBE_ERROR_MSGVER_1'));
			}
		}

		$this->workflow->addEventHandler($this->name, $eventHandler);

		$timestamp = CBPSchedulerService::calculateExpirationTime($expiresAt);
		$period = $this->getConvertedForLogTimestamp($timestamp);

		$this->logMessage(
			Loc::getMessage(
				'BPDA_TRACK1',
				[
					'#PERIOD#' => $period
				]
			)
		);

		return true;
	}

	public function Unsubscribe(IBPActivityExternalEventListener $eventHandler)
	{
		$schedulerService = $this->workflow->getService('SchedulerService');
		if ($this->subscriptionId > 0)
		{
			$schedulerService->unSubscribeOnTime($this->subscriptionId);
			$this->subscriptionId = 0;
		}

		$this->workflow->removeEventHandler($this->name, $eventHandler);
	}

	public function OnExternalEvent($arEventParameters = [])
	{
		if ($this->executionStatus != CBPActivityExecutionStatus::Closed)
		{
			if (!empty($arEventParameters['DebugEvent']))
			{
				$this->writeToTrackingService(
					Loc::getMessage('BPDA_DEBUG_EVENT'),
					0,
					CBPTrackingType::Debug
				);
			}

			$this->Unsubscribe($this);
			$this->workflow->closeActivity($this);
		}
	}

	public function onDebugEvent(array $eventParameters = [])
	{
		$eventParameters['DebugEvent'] = true;
		$this->OnExternalEvent($eventParameters);
	}

	public static function validateProperties($arTestProperties = [], CBPWorkflowTemplateUser $user = null)
	{
		$errors = [];

		if (empty($arTestProperties['TimeoutDuration']) && empty($arTestProperties['TimeoutTime']))
		{
			$errors[] = [
				'code' => 'NotExist',
				'parameter' => 'TimeoutDuration',
				'message' => GetMessage('BPDA_EMPTY_PROP')
			];
		}

		return array_merge($errors, parent::validateProperties($arTestProperties, $user));
	}

	private function CalculateTimeoutDuration()
	{
		$timeoutDuration = ($this->isPropertyExists('TimeoutDuration') ? $this->TimeoutDuration : 0);

		$timeoutDurationType = $this->TimeoutDurationType;
		$timeoutDurationType = mb_strtolower($timeoutDurationType);
		if (!in_array($timeoutDurationType, ['s', 'd', 'h', 'm']))
		{
			$timeoutDurationType = 's';
		}

		$timeoutDuration = intval($timeoutDuration);
		switch ($timeoutDurationType)
		{
			case 'd':
				$timeoutDuration *= 3600 * 24;
				break;
			case 'h':
				$timeoutDuration *= 3600;
				break;
			case 'm':
				$timeoutDuration *= 60;
				break;
			default:
				break;
		}

		return min($timeoutDuration, 3600 * 24 * 365 * 5);
	}

	protected function logMessage(string $message): void
	{
		if ($this->needWriteToLog())
		{
			$this->writeToTrackingService($message);

			return;
		}

		$this->setStatusTitle($message);
	}

	protected function needWriteToLog(): bool
	{
		$writeToLog = $this->WriteToLog;
		if ($writeToLog === 'Y')
		{
			return true;
		}

		$trackingService = $this->workflow->getService('TrackingService');
		if ($trackingService && $trackingService->isForcedMode($this->getWorkflowInstanceId()))
		{
			return true;
		}

		return false;
	}

	protected function getConvertedForLogTimestamp(int $timestamp): string
	{
		$convertedFullTimestamp = ConvertTimeStamp($timestamp, 'FULL');

		return
			$this->needWriteToLog()
				? sprintf('[timestamp=%u]%s[/timestamp]', $timestamp, $convertedFullTimestamp)
				: sprintf('%s (%s)', $convertedFullTimestamp, date('P', $timestamp))
			;
	}

	/**
	 * The fields of the old dialog under their own names, so the save stays with GetPropertiesDialogValues().
	 * The getters read a node the way the dialog does, except for the unit: it is lower-cased like the run does.
	 */
	protected static function getPropertiesMap(array $documentType, array $context = []): array
	{
		$map = [
			'TimeoutMode' => [
				'Name' => Loc::getMessage('BPDA_ACTIVITY_MAP_MODE'),
				'FieldName' => 'time_type_selector',
				'Type' => FieldType::SELECT,
				'Options' => [
					'delay' => Loc::getMessage('BPDA_ACTIVITY_MAP_MODE_DELAY'),
					'time' => Loc::getMessage('BPDA_ACTIVITY_MAP_MODE_TIME'),
				],
				'Settings' => ['ShowEmptyValue' => false],
				'AllowSelection' => false,
				'Getter' => static function ($dialog, $property, $activity): string {
					$properties = $activity['Properties'] ?? null;

					return (is_array($properties) && !empty($properties['TimeoutTime'])) ? 'time' : 'delay';
				},
			],
			'TimeoutDuration' => [
				'Name' => Loc::getMessage('BPDA_ACTIVITY_MAP_DURATION'),
				'FieldName' => 'delay_time',
				'Type' => FieldType::INT,
				'AllowSelection' => true,
				'Getter' => static function ($dialog, $property, $activity): mixed {
					$properties = $activity['Properties'] ?? null;
					if (self::isNewNode($properties))
					{
						return 1;
					}

					return $properties['TimeoutDuration'] ?? 0;
				},
			],
			'TimeoutDurationType' => [
				'Name' => Loc::getMessage('BPDA_ACTIVITY_MAP_DURATION_TYPE'),
				'FieldName' => 'delay_type',
				'Type' => FieldType::SELECT,
				'Options' => [
					's' => Loc::getMessage('BPDA_ACTIVITY_MAP_DURATION_TYPE_S'),
					'm' => Loc::getMessage('BPDA_ACTIVITY_MAP_DURATION_TYPE_M'),
					'h' => Loc::getMessage('BPDA_ACTIVITY_MAP_DURATION_TYPE_H'),
					'd' => Loc::getMessage('BPDA_ACTIVITY_MAP_DURATION_TYPE_D'),
				],
				'Settings' => ['ShowEmptyValue' => false],
				'AllowSelection' => false,
				'Getter' => static function ($dialog, $property, $activity): string {
					$properties = $activity['Properties'] ?? null;
					if (self::isNewNode($properties))
					{
						return 'h';
					}

					$type = $properties['TimeoutDurationType'] ?? '';
					$type = is_scalar($type) ? mb_strtolower((string)$type) : '';

					return in_array($type, self::DURATION_TYPES, true) ? $type : 's';
				},
			],
			'TimeoutTime' => [
				'Name' => Loc::getMessage('BPDA_ACTIVITY_MAP_DATE'),
				'FieldName' => 'delay_date',
				// A string, as the date of the absence: the date control may carry an expression in its companion
				// field, which the parsing of the dialog does not read.
				'Type' => FieldType::STRING,
				// An example of the current date in the format the save parses it by (MakeTimeStamp), as the field has
				// no calendar to show it.
				'Description' => Loc::getMessage(
					'BPDA_ACTIVITY_MAP_DATE_DESCRIPTION',
					['#EXAMPLE#' => ConvertTimeStamp(time(), 'FULL')],
				),
				'AllowSelection' => true,
				'Getter' => static function ($dialog, $property, $activity): string {
					$time = $activity['Properties']['TimeoutTime'] ?? '';
					if (empty($time) || !is_scalar($time))
					{
						return '';
					}

					if (CBPActivity::isExpression($time))
					{
						return (string)$time;
					}

					return is_numeric($time) ? (string)ConvertTimeStamp((int)$time, 'FULL') : '';
				},
			],
			'TimeoutTimeIsLocal' => [
				'Name' => Loc::getMessage('BPDA_ACTIVITY_MAP_DATE_IS_LOCAL'),
				'FieldName' => 'delay_date_is_local',
				'Type' => FieldType::BOOL,
				'AllowSelection' => false,
				'Getter' => static function ($dialog, $property, $activity): string {
					return (($activity['Properties']['TimeoutTimeIsLocal'] ?? null) === 'Y') ? 'Y' : 'N';
				},
			],
			'WriteToLog' => [
				'Name' => Loc::getMessage('BPDA_ACTIVITY_MAP_WRITE_TO_LOG'),
				'FieldName' => 'delay_write_to_log',
				'Type' => FieldType::BOOL,
				'AllowSelection' => false,
				'Getter' => static function ($dialog, $property, $activity): string {
					return (($activity['Properties']['WriteToLog'] ?? null) === 'Y') ? 'Y' : 'N';
				},
			],
		];

		$limits = self::getDelayLimitsDescription();
		if ($limits !== '')
		{
			$map['TimeoutDuration']['Description'] = $limits;
		}

		// The dialog hides the flag there as well: such a process writes no log of its own.
		// The settings of the new designer build the map without a document type.
		$isRestrictedTracking = CBPRuntime::getRuntime()->getTrackingService() instanceof RestrictedTracking;
		if (
			$isRestrictedTracking
			&& count($documentType) === 3
			&& CBPHelper::isEqualDocument($documentType, Workflow::getComplexType())
		)
		{
			unset($map['WriteToLog']);
		}

		return $map;
	}

	/**
	 * A node is new when it holds neither an interval nor a date: the service properties of the panel
	 * do not count, and a saved template always holds one of the two.
	 */
	private static function isNewNode(mixed $properties): bool
	{
		return
			!is_array($properties)
			|| (!array_key_exists('TimeoutDuration', $properties) && !array_key_exists('TimeoutTime', $properties))
		;
	}

	/** The limits of the old dialog ({@see CBPViewHelper::renderDelayLimitsInfo()}) as plain text. */
	private static function getDelayLimitsDescription(): string
	{
		$delayMinLimit = (int)CBPSchedulerService::getDelayMinLimit();
		$delayMaxDays = CBPSchedulerService::getDelayMaxDays();

		if ($delayMinLimit <= 0 && $delayMaxDays <= 0)
		{
			return '';
		}

		$viewHelperFile = \Bitrix\Main\Loader::getLocal('modules/bizproc/classes/general/viewhelper.php');
		if ($viewHelperFile)
		{
			Loc::loadMessages($viewHelperFile);
		}

		$lines = [];
		if ($delayMinLimit > 0)
		{
			$lines[] = Loc::getMessage(
				'BIZPROC_VIEW_HELPER_DELAY_MIN_TEXT',
				['#VALUE#' => CBPHelper::FormatTimePeriod($delayMinLimit)],
			);
		}
		if ($delayMaxDays > 0)
		{
			$lines[] = Loc::getMessage(
				'BIZPROC_VIEW_HELPER_DELAY_MAX_TEXT',
				['#VALUE#' => CBPHelper::FormatTimePeriod($delayMaxDays * 24 * 60 * 60)],
			);
		}

		return implode("\n", array_filter($lines));
	}

	public static function GetPropertiesDialog(
		$documentType,
		$activityName,
		$arWorkflowTemplate,
		$arWorkflowParameters,
		$arWorkflowVariables,
		$arCurrentValues = null,
		$formName = '',
		$popupWindow = null,
		$siteId = ''
	)
	{
		if (!is_array($arCurrentValues))
		{
			$arCurrentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);

			if (is_array($arCurrentActivity['Properties']))
			{
				$arCurrentValues['delay_time'] = $arCurrentActivity['Properties']['TimeoutDuration'] ?? 0;
				$arCurrentValues['delay_type'] = $arCurrentActivity['Properties']['TimeoutDurationType'] ?? 'i';
				$arCurrentValues['delay_date'] = $arCurrentActivity['Properties']['TimeoutTime'] ?? '';
				if ($arCurrentValues['delay_date'] && !CBPActivity::isExpression($arCurrentValues['delay_date']))
				{
					$arCurrentValues['delay_date'] = ConvertTimeStamp($arCurrentValues['delay_date'], 'FULL');
				}
				$arCurrentValues['delay_date_is_local'] = $arCurrentActivity['Properties']['TimeoutTimeIsLocal'] ?? 'N';
				$arCurrentValues['delay_write_to_log'] = $arCurrentActivity['Properties']['WriteToLog'] ?? 'N';
			}

			if (
				is_array($arCurrentValues)
				&& array_key_exists('delay_time', $arCurrentValues)
				&& (intval($arCurrentValues['delay_time']) > 0)
				&& !array_key_exists('delay_type', $arCurrentValues)
			)
			{
				$arCurrentValues['delay_time'] = intval($arCurrentValues['delay_time']);

				$arCurrentValues['delay_type'] = 's';
				if ($arCurrentValues['delay_time'] % (3600 * 24) == 0)
				{
					$arCurrentValues['delay_time'] = $arCurrentValues['delay_time'] / (3600 * 24);
					$arCurrentValues['delay_type'] = 'd';
				}
				elseif ($arCurrentValues['delay_time'] % 3600 == 0)
				{
					$arCurrentValues['delay_time'] = $arCurrentValues['delay_time'] / 3600;
					$arCurrentValues['delay_type'] = 'h';
				}
				elseif ($arCurrentValues['delay_time'] % 60 == 0)
				{
					$arCurrentValues['delay_time'] = $arCurrentValues['delay_time'] / 60;
					$arCurrentValues['delay_type'] = 'm';
				}
			}
		}

		if (!is_array($arCurrentValues) || !array_key_exists('delay_type', $arCurrentValues))
		{
			$arCurrentValues['delay_type'] = 's';
		}
		if (
			!is_array($arCurrentValues)
			|| !array_key_exists('delay_time', $arCurrentValues)
			&& !array_key_exists('delay_date', $arCurrentValues)
		)
		{
			$arCurrentValues['delay_time'] = 1;
			$arCurrentValues['delay_type'] = 'h';
		}

		if (!is_array($arCurrentValues) || !array_key_exists('delay_date_is_local', $arCurrentValues))
		{
			$arCurrentValues['delay_date_is_local'] = 'N';
		}

		if (!is_array($arCurrentValues) || !array_key_exists('delay_write_to_log', $arCurrentValues))
		{
			$arCurrentValues['delay_write_to_log'] = 'N';
		}

		return new \Bitrix\Bizproc\Activity\PropertiesDialog(__FILE__, array(
			'documentType' => $documentType,
			'activityName' => $activityName,
			'workflowTemplate' => $arWorkflowTemplate,
			'workflowParameters' => $arWorkflowParameters,
			'workflowVariables' => $arWorkflowVariables,
			'currentValues' => $arCurrentValues,
			'formName' => $formName,
			'siteId' => $siteId
		));
	}

	public static function GetPropertiesDialogValues(
		$documentType,
		$activityName,
		&$arWorkflowTemplate,
		&$arWorkflowParameters,
		&$arWorkflowVariables,
		$arCurrentValues,
		&$errors
	)
	{
		$errors = [];
		$properties = [];

		if ($arCurrentValues['time_type_selector'] == 'time')
		{
			if (CBPDocument::isExpression($arCurrentValues['delay_date']))
			{
				$arCurrentValues['delay_date_x'] = $arCurrentValues['delay_date'];
				$arCurrentValues['delay_date'] = '';
			}

			if ($arCurrentValues['delay_date'] <> '' && $d = MakeTimeStamp($arCurrentValues['delay_date']))
			{
				$properties['TimeoutTime'] = $d;
			}
			elseif (
				$arCurrentValues['delay_date_x'] <> ''
				&& CBPActivity::isExpression($arCurrentValues['delay_date_x'])
			)
			{
				$properties['TimeoutTime'] = $arCurrentValues['delay_date_x'];
			}

			$properties['TimeoutTimeIsLocal'] = ($arCurrentValues['delay_date_is_local'] === 'Y') ? 'Y' : 'N';
		}
		else
		{
			$properties['TimeoutDuration'] = $arCurrentValues['delay_time'];
			$properties['TimeoutDurationType'] = $arCurrentValues['delay_type'];
		}

		$properties['WriteToLog'] = CBPHelper::getBool($arCurrentValues['delay_write_to_log'] ?? null) ? 'Y' : 'N';

		$user = new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser);
		$errors = self::validateProperties($properties, $user);
		if (count($errors) > 0)
		{
			return false;
		}

		$currentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
		$currentActivity['Properties'] = $properties;

		return true;
	}

	private function getDelayAutomationTrack(array $delayIntervalProperties): array
	{
		$delayInterval = \Bitrix\Bizproc\Automation\Engine\DelayInterval::createFromActivityProperties($delayIntervalProperties);
		$parsed = static::parseExpression($delayInterval->getBasis());
		if (!$parsed)
		{
			return [
				$delayInterval->toArray(),
				[
					'fieldName' => null,
					'fieldValue' => '',
				]
			];
		}

		[$fieldProperty, $fieldValue] = $this->getRuntimeProperty($parsed['object'], $parsed['field'], $this);
		if ($parsed['object'] !== \Bitrix\Bizproc\Workflow\Template\SourceType::System)
		{
			$fieldName = $fieldProperty['Name'] ?? $parsed['field'];
		}
		else
		{
			$fieldName = null;
			$fieldValue = $this->parseValue($delayInterval->getBasis());
		}
		$fieldValue = $fieldValue ? $this->timeoutTimeToTimestamp($fieldValue, $delayIntervalProperties) : '';
		if ($fieldValue)
		{
			$fieldValue = sprintf(
				'%s (%s)',
				ConvertTimeStamp($fieldValue, 'FULL'),
				date('P', $fieldValue)
			);
		}

		return array_merge(
			$delayInterval->toArray(),
			[
				'fieldName' => $fieldName,
				'fieldValue' => $fieldValue,
			]
		);
	}

	private function timeoutTimeToTimestamp($timeoutTime, $delayIntervalProperties)
	{
		$isLocalTime = ($this->parseValue($delayIntervalProperties['TimeoutTimeIsLocal']) === 'Y');

		if ($timeoutTime instanceof \Bitrix\Bizproc\BaseType\Value\Date)
		{
			return $timeoutTime->getTimestamp();
		}

		if (!is_numeric($timeoutTime))
		{
			$timeoutTime = MakeTimeStamp((string) $timeoutTime);
		}

		if ($isLocalTime)
		{
			$timeoutTime -= \CTimeZone::GetOffset();
		}

		return $timeoutTime;
	}
}
