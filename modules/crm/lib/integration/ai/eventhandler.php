<?php

namespace Bitrix\Crm\Integration\AI;

use Bitrix\AI\Context;
use Bitrix\AI\Engine;
use Bitrix\AI\Engine\IEngine;
use Bitrix\AI\Quality;
use Bitrix\AI\Tuning;
use Bitrix\Crm\Activity\Provider\Call;
use Bitrix\Crm\Activity\Provider\RepeatSale;
use Bitrix\Crm\Copilot\AiQueueBuffer\Controller\AiQueueBufferController;
use Bitrix\Crm\Copilot\AiQueueBuffer\Entity\AiQueueBufferItem;
use Bitrix\Crm\Copilot\AiQueueBuffer\Provider\FillRepeatSaleTipsProvider;
use Bitrix\Crm\Copilot\Pipeline\OperationRegistry;
use Bitrix\Crm\Copilot\Pipeline\PipelineExecutor;
use Bitrix\Crm\Copilot\Pipeline\ScenarioResolver;
use Bitrix\Crm\Feature\AiSummary;
use Bitrix\Crm\Integration\AI\Enum\GlobalSetting;
use Bitrix\Crm\Integration\AI\Model\EO_Queue;
use Bitrix\Crm\Integration\AI\Model\QueueTable;
use Bitrix\Crm\Integration\AI\Operation\AbstractOperation;
use Bitrix\Crm\Integration\AI\Operation\Autostart\AutoLauncher;
use Bitrix\Crm\Integration\AI\Operation\GenerateCallScriptFromDialog;
use Bitrix\Crm\Integration\AI\Operation\Scenario;
use Bitrix\Crm\Integration\AI\Operation\SummarizeCallTranscription;
use Bitrix\Crm\Integration\Analytics\Builder\AI\CallActivityWithAudioRecordingEvent;
use Bitrix\Crm\Integration\Analytics\Dictionary;
use Bitrix\Crm\Integration\VoxImplant;
use Bitrix\Crm\Integration\VoxImplantManager;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Event;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\EventResult;
use Bitrix\Main\ORM\Fields\FieldTypeMask;
use CCrmOwnerType;

final class EventHandler
{
	public const SETTINGS_FILL_ITEM_FROM_CALL_ENABLED_CODE = 'crm_copilot_fill_item_from_call_enabled';
	public const SETTINGS_FILL_ITEM_FROM_CALL_ENGINE_AUDIO_CODE = 'crm_copilot_fill_item_from_call_engine_audio';
	public const SETTINGS_FILL_ITEM_FROM_CALL_ENGINE_TEXT_CODE = 'crm_copilot_fill_item_from_call_engine_text';
	public const SETTINGS_FILL_CRM_TEXT_ENABLED_CODE = 'crm_copilot_fill_crm_text_enabled';
	public const SETTINGS_CALL_ASSESSMENT_ENABLED_CODE = 'crm_copilot_call_assessment_enabled';
	public const SETTINGS_MESSAGESENDER_EDITOR_ENABLED_CODE = 'crm_copilot_message_sender_editor_enabled';
	public const SETTINGS_CALL_ASSESSMENT_ENGINE_CODE = 'crm_copilot_call_assessment_engine_code';
	public const SETTINGS_REPEAT_SALE_ENABLED_CODE = 'crm_copilot_repeat_sale_enabled';
	public const SETTINGS_REPEAT_SALE_ENGINE_CODE = 'crm_copilot_repeat_sale_engine_code';
	public const SETTINGS_REPEAT_SALE_SCREENING_ITEM_ENABLED_CODE = 'crm_copilot_repeat_sale_screening_item_enabled';
	public const SETTINGS_REPEAT_SALE_SCREENING_ITEM_ENGINE_CODE = 'crm_copilot_repeat_sale_screening_item_code';
	public const SETTINGS_ANALYZE_COMMUNICATION_ENABLED_CODE = 'crm_copilot_analyze_communication_enabled';
	public const SETTINGS_ANALYZE_COMMUNICATION_ENGINE_CODE = 'crm_copilot_analyze_communication_engine_code';
	public const SETTINGS_SUMMARIZE_ENABLED_CODE = 'crm_copilot_summarize_enabled';
	public const SETTINGS_SUMMARIZE_ENGINE_CODE = 'crm_copilot_summarize_engine_code';
	public const SETTINGS_CLIENT_SUMMARY_ENABLED_CODE = 'crm_copilot_client_summary_enabled';

	public const ENGINE_CATEGORY = 'text';

	private const SETTINGS_GROUP_CODE = 'crm_copilot';

	// region Tuning
	public static function onTuningLoad(): EventResult
	{
		$result = new EventResult();

		$items = [];
		$groups = [];
		$itemRelations = [];

		if (Engine::getByCategory(self::ENGINE_CATEGORY, Context::getFake()))
		{
			$items[self::SETTINGS_FILL_CRM_TEXT_ENABLED_CODE] = [
				'group' => Tuning\Defaults::GROUP_TEXT,
				'header' => Loc::getMessage(
					'CRM_INTEGRATION_AI_EVENTHANDLER_SETTINGS_FILL_TODO_TEXT_HEADER',
					['#COPILOT_NAME#' => AIManager::getCopilotName()],
				),
				'title' => Loc::getMessage('CRM_INTEGRATION_AI_EVENTHANDLER_SETTINGS_FILL_TODO_TEXT_TITLE'),
				'type' => Tuning\Type::BOOLEAN,
				'default' => true,
				'sort' => 600,
			];

			$items[self::SETTINGS_MESSAGESENDER_EDITOR_ENABLED_CODE] = [
				'group' => Tuning\Defaults::GROUP_TEXT,
				'header' => Loc::getMessage(
					'CRM_INTEGRATION_AI_EVENTHANDLER_SETTINGS_MESSAGESENDER_EDITOR_HEADER',
					['#COPILOT_NAME#' => AIManager::getCopilotName()],
				),
				'title' => Loc::getMessage('CRM_INTEGRATION_AI_EVENTHANDLER_SETTINGS_MESSAGESENDER_EDITOR_TITLE'),
				'type' => Tuning\Type::BOOLEAN,
				'default' => true,
				'sort' => 700,
			];
		}

		if (AIManager::isAiCallProcessingEnabled())
		{
			$groups[self::SETTINGS_GROUP_CODE] = [
				'title' => Loc::getMessage(
					'CRM_INTEGRATION_AI_EVENTHANDLER_SETTINGS_GROUP_TITLE',
					['#COPILOT_NAME#' => AIManager::getCopilotName()],
				),
				'description' => Loc::getMessage(
					'CRM_INTEGRATION_AI_EVENTHANDLER_SETTINGS_GROUP_DESCRIPTION',
					['#COPILOT_NAME#' => AIManager::getCopilotName()],
				),
				'helpdesk' => 18799442,
			];

			$quality = new Quality([
				Quality::QUALITIES['transcribe'],
			]);
			$items[self::SETTINGS_FILL_ITEM_FROM_CALL_ENGINE_AUDIO_CODE] = array_merge(
				Tuning\Defaults::getProviderSelectFieldParams(Engine::CATEGORIES['audio'], $quality),
				[
					'group' => self::SETTINGS_GROUP_CODE,
					'title' => Loc::getMessage('CRM_INTEGRATION_AI_EVENTHANDLER_SETTINGS_ENGINE_AUDIO_TITLE'),
					'sort' => 5,
				],
			);

			$items[self::SETTINGS_SUMMARIZE_ENABLED_CODE] = [
				'group' => self::SETTINGS_GROUP_CODE,
				'title' => Loc::getMessage(
					'CRM_INTEGRATION_AI_EVENTHANDLER_SETTING_SUMMARIZE_TITLE',
					['#COPILOT_NAME#' => AIManager::getCopilotName()],
				),
				'header' => Loc::getMessage(
					'CRM_INTEGRATION_AI_EVENTHANDLER_SETTINGS_SUMMARIZE_HEADER',
					['#COPILOT_NAME#' => AIManager::getCopilotName()],
				),
				'type' => Tuning\Type::BOOLEAN,
				'default' => true,
				'sort' => 10,
			];

			$items[self::SETTINGS_FILL_ITEM_FROM_CALL_ENABLED_CODE] = [
				'group' => self::SETTINGS_GROUP_CODE,
				'title' => Loc::getMessage(
					'CRM_INTEGRATION_AI_EVENTHANDLER_SETTINGS_FILL_ITEM_FROM_CALL_TITLE',
					['#COPILOT_NAME#' => AIManager::getCopilotName()],
				),
				'header' => Loc::getMessage(
					'CRM_INTEGRATION_AI_EVENTHANDLER_SETTINGS_FILL_ITEM_FROM_CALL_HEADER',
					['#COPILOT_NAME#' => AIManager::getCopilotName()],
				),
				'type' => Tuning\Type::BOOLEAN,
				'default' => true,
				'sort' => 20,
			];

			$quality = new Quality([
				Quality::QUALITIES['fields_highlight'],
				Quality::QUALITIES['translate'],
			]);
			$items[self::SETTINGS_FILL_ITEM_FROM_CALL_ENGINE_TEXT_CODE] = array_merge(
				Tuning\Defaults::getProviderSelectFieldParams(Engine::CATEGORIES['text'], $quality),
				[
					'group' => self::SETTINGS_GROUP_CODE,
					'title' => Loc::getMessage('CRM_INTEGRATION_AI_EVENTHANDLER_SETTINGS_ENGINE_TEXT_TITLE'),
					'sort' => 24,
				],
			);

			// Trade-off: TEXT engine is shared with Summarize, but tied to FillItemFromCall here
			// because the Tuning UI (ai-page.js) doesn't support OR-visibility across multiple
			// parents — registering under both would race show/hide on the same DOM node.
			$itemRelations[self::SETTINGS_FILL_ITEM_FROM_CALL_ENABLED_CODE] = [
				self::SETTINGS_FILL_ITEM_FROM_CALL_ENGINE_TEXT_CODE,
			];

			$items[self::SETTINGS_CALL_ASSESSMENT_ENABLED_CODE] = [
				'group' => self::SETTINGS_GROUP_CODE,
				'title' => Loc::getMessage(
					'CRM_INTEGRATION_AI_EVENTHANDLER_SETTING_CALL_ASSESSMENT_TITLE',
					['#COPILOT_NAME#' => AIManager::getCopilotName()],
				),
				'header' => Loc::getMessage(
					'CRM_INTEGRATION_AI_EVENTHANDLER_SETTINGS_CALL_ASSESSMENT_HEADER',
					['#COPILOT_NAME#' => AIManager::getCopilotName()],
				),
				'type' => Tuning\Type::BOOLEAN,
				'default' => true,
				'sort' => 30,
			];

			$quality = new Quality([
				Quality::QUALITIES['scoring'] ?? Quality::QUALITIES['translate'],
			]);

			$items[self::SETTINGS_CALL_ASSESSMENT_ENGINE_CODE] = [
				...Tuning\Defaults::getProviderSelectFieldParams(Engine::CATEGORIES['text'], $quality),
				'group' => self::SETTINGS_GROUP_CODE,
				'title' => Loc::getMessage('CRM_INTEGRATION_AI_EVENTHANDLER_SETTINGS_CALL_ASSESSMENT_ENGINE_TITLE'),
				'sort' => 32,
			];

			$itemRelations[self::SETTINGS_CALL_ASSESSMENT_ENABLED_CODE] = [
				self::SETTINGS_CALL_ASSESSMENT_ENGINE_CODE,
			];

			$availabilityChecker = Container::getInstance()->getRepeatSaleAvailabilityChecker();
			if ($availabilityChecker->isAvailable())
			{
				$items[self::SETTINGS_REPEAT_SALE_ENABLED_CODE] = [
					'group' => self::SETTINGS_GROUP_CODE,
					'title' => Loc::getMessage(
						'CRM_INTEGRATION_AI_EVENTHANDLER_SETTING_REPEAT_SALE_TITLE',
						['#COPILOT_NAME#' => AIManager::getCopilotName()],
					),
					'header' => Loc::getMessage(
						'CRM_INTEGRATION_AI_EVENTHANDLER_SETTINGS_REPEAT_SALE_HEADER',
						['#COPILOT_NAME#' => AIManager::getCopilotName()],
					),
					'type' => Tuning\Type::BOOLEAN,
					'default' => true,
					'sort' => 40,
				];

				$quality = new Quality([
					Quality::QUALITIES['scoring'] ?? Quality::QUALITIES['translate'],
				]);

				$items[self::SETTINGS_REPEAT_SALE_ENGINE_CODE] = [
					...Tuning\Defaults::getProviderSelectFieldParams(Engine::CATEGORIES['text'], $quality),
					'group' => self::SETTINGS_GROUP_CODE,
					'title' => Loc::getMessage('CRM_INTEGRATION_AI_EVENTHANDLER_SETTINGS_REPEAT_SALE_ENGINE_TITLE'),
					'sort' => 42,
				];

				$itemRelations[self::SETTINGS_REPEAT_SALE_ENABLED_CODE] = [
					self::SETTINGS_REPEAT_SALE_ENGINE_CODE,
				];
			}

			$items[self::SETTINGS_ANALYZE_COMMUNICATION_ENABLED_CODE] = [
				'group' => self::SETTINGS_GROUP_CODE,
				'title' => Loc::getMessage(
					'CRM_INTEGRATION_AI_EVENTHANDLER_SETTING_ANALYZE_COMMUNICATION_TITLE',
					['#COPILOT_NAME#' => AIManager::getCopilotName()],
				),
				'header' => Loc::getMessage(
					'CRM_INTEGRATION_AI_EVENTHANDLER_SETTINGS_ANALYZE_COMMUNICATION_HEADER',
					['#COPILOT_NAME#' => AIManager::getCopilotName()],
				),
				'type' => Tuning\Type::BOOLEAN,
				'default' => true,
				'sort' => 50,
			];

			$quality = new Quality([
				Quality::QUALITIES['scoring'] ?? Quality::QUALITIES['translate'],
			]);

			$items[self::SETTINGS_ANALYZE_COMMUNICATION_ENGINE_CODE] = [
				...Tuning\Defaults::getProviderSelectFieldParams(Engine::CATEGORIES['text'], $quality),
				'group' => self::SETTINGS_GROUP_CODE,
				'title' => Loc::getMessage('CRM_INTEGRATION_AI_EVENTHANDLER_SETTINGS_ANALYZE_COMMUNICATION_ENGINE_TITLE'),
				'sort' => 52,
			];

			$itemRelations[self::SETTINGS_ANALYZE_COMMUNICATION_ENABLED_CODE] = [
				self::SETTINGS_ANALYZE_COMMUNICATION_ENGINE_CODE,
			];

			if (Feature::isEnabled(AiSummary::class))
			{
				$items[self::SETTINGS_CLIENT_SUMMARY_ENABLED_CODE] = [
					'group' => self::SETTINGS_GROUP_CODE,
					'title' => Loc::getMessage(
						'CRM_INTEGRATION_AI_EVENTHANDLER_SETTING_CLIENT_SUMMARY_TITLE',
						['#COPILOT_NAME#' => AIManager::getCopilotName()],
					),
					'header' => Loc::getMessage(
						'CRM_INTEGRATION_AI_EVENTHANDLER_SETTINGS_CLIENT_SUMMARY_HEADER',
						['#COPILOT_NAME#' => AIManager::getCopilotName()],
					),
					'type' => Tuning\Type::BOOLEAN,
					'default' => true,
					'sort' => 60,
				];
			}
		}

		$result->modifyFields([
			'groups' => $groups,
			'items' => $items,
			'itemRelations' => [
				self::SETTINGS_GROUP_CODE => $itemRelations,
			],
		]);

		return $result;
	}
	// endregion

	// region Queue
	public static function onQueueJobExecute(Event $event): void
	{
		if (!AIManager::isAiCallProcessingEnabled())
		{
			return;
		}

		AIManager::logger()->info(
			'{date}: Received event {eventName}: {event}' . PHP_EOL,
			[
				'eventName' => __FUNCTION__,
				'event' => $event,
			],
		);

		$hash = self::getValidJobHash($event);
		if ($hash === null)
		{
			return;
		}

		$job = self::findQueueJobForEvent($event, $hash);
		if (!self::isJobProcessable($job))
		{
			return;
		}

		$restored = JobRepository::getInstance()->getLaunchContextByJobId((int)$job->requireId());
		if (!$restored->isSuccess())
		{
			return;
		}
		$launchContext = $restored->getData()['context'];
		if ($launchContext !== null)
		{
			$engine = $event->getParameter('engine');
			$savedEngineContext = $restored->getData()['engineContext'];
			if (!($engine instanceof IEngine)
				|| $engine->getContext()->getParameters() !== $savedEngineContext->getParameters())
			{
				return;
			}
		}
		$eventExtra = self::extractContextExtraFromEngineContext($event);
		if ($launchContext === null
			&& (array_key_exists('crmAiLaunch', $eventExtra) || array_key_exists('crmAiLaunchVersion', $eventExtra)))
		{
			return;
		}

		// Pipeline continuation: determine scenario and launch next step
		// @todo: duplicate callback protection — if the AI queue delivers the same hash twice,
		// continueAfterCompletion may attempt to launch the next step twice.
		// AbstractOperation::checkPreviousJobs provides partial deduplication, but there is a
		// TOCTOU window between read and continueAfterCompletion. For AnalyzeCommunication this
		// can produce duplicate ToDo / EntityExclusion activities. Plan: add an atomic CONTINUED
		// flag on the job row (UPDATE ... WHERE id=? AND continued=0) and bail when affected_rows=0.
		$result = self::getQueueJobExecuteResult($event, $job);
		if ($result === null && (int)$job->requireTypeId() === SummarizeCallTranscription::TYPE_ID)
		{
			$result = new Result(
				SummarizeCallTranscription::TYPE_ID,
				new ItemIdentifier(CCrmOwnerType::Activity, (int)$job->requireEntityId()),
				jobId: (int)$job->requireId(),
				isPending: false,
			);
		}
		if ($result)
		{
			$nextTypeId = $job->requireNextTypeId();
			$scenarioName = $launchContext?->getScenarioName() ?? ScenarioResolver::resolve(
				(int)$job->requireTypeId(),
				$nextTypeId !== null ? (int)$nextTypeId : null,
				self::extractScenarioNameFromEngineContext($event),
			);
			if ($scenarioName === null && $result->getTypeId() === SummarizeCallTranscription::TYPE_ID)
			{
				$scenarioName = Scenario::SUMMARIZE_SCENARIO;
			}
			if ($scenarioName !== null)
			{
				ServiceLocator::getInstance()->get(PipelineExecutor::class)->continueAfterCompletion(
					$result,
					$scenarioName,
					self::extractFillTargetFromEngineContext($event),
					self::extractContextExtraFromEngineContext($event),
				);
			}
		}

		AIManager::logger()->debug(
			'{date}: Event {eventName} was processed with result {result}' . PHP_EOL,
			[
				'eventName' => __FUNCTION__,
				'result' => $result,
			],
		);
	}

	public static function onQueueJobFail(Event $event): void
	{
		if (!AIManager::isAiCallProcessingEnabled())
		{
			return;
		}

		AIManager::logger()->info(
			'{date}: Received event {eventName}: {event}' . PHP_EOL,
			[
				'eventName' => __FUNCTION__,
				'event' => $event,
			],
		);

		$hash = self::getValidJobHash($event);
		if ($hash === null)
		{
			return;
		}

		$job = self::findQueueJobForEvent($event, $hash);
		if (!self::isJobProcessable($job))
		{
			return;
		}

		$restored = JobRepository::getInstance()->getLaunchContextByJobId((int)$job->requireId());
		if (!$restored->isSuccess())
		{
			return;
		}
		if ($restored->getData()['context'] !== null)
		{
			$engine = $event->getParameter('engine');
			if (!($engine instanceof IEngine)
				|| $engine->getContext()->getParameters() !== $restored->getData()['engineContext']->getParameters())
			{
				return;
			}
		}
		$eventExtra = self::extractContextExtraFromEngineContext($event);
		if ($restored->getData()['context'] === null
			&& (array_key_exists('crmAiLaunch', $eventExtra) || array_key_exists('crmAiLaunchVersion', $eventExtra)))
		{
			return;
		}

		$operationClass = ServiceLocator::getInstance()->get(OperationRegistry::class)->getByTypeId((int)$job->requireTypeId());
		if ($operationClass !== null)
		{
			$result = $operationClass::onQueueJobFail($event, $job);
			if ($result->getTypeId() === SummarizeCallTranscription::TYPE_ID)
			{
				ServiceLocator::getInstance()->get(PipelineExecutor::class)->continueAfterCompletion(
					$result,
					Scenario::SUMMARIZE_SCENARIO,
				);
			}
		}
	}
	//endregion

	// region History
	/**
	 * TEMPORARY HACK: in the generate_call_criteria, dialog_quality_scorer and
	 * script_description_generator scenarios the rendered prompt
	 * (call transcription + criteria) does not fit
	 * into b_ai_history.REQUEST_TEXT (MySQL TEXT, hard 65 535 byte limit).
	 * Widening the column is not allowed for now, so we trim REQUEST_TEXT here -
	 * this is an OnBeforeAdd on the history table, the actual prompt sent to the
	 * AI engine is not affected.
	 */
	public static function onBeforeAiHistoryAdd(Event $event): EventResult
	{
		$result = new EventResult();

		$fields = $event->getParameter('fields') ?? [];

		$requestText = $fields['REQUEST_TEXT'] ?? null;
		if (!is_string($requestText) || $requestText === '')
		{
			return $result;
		}

		$payloadJson = $fields['PAYLOAD'] ?? '';
		if (
			!is_string($payloadJson)
			|| (
				!str_contains($payloadJson, 'generate_call_criteria')
				&& !str_contains($payloadJson, 'dialog_quality_scorer')
				&& !str_contains($payloadJson, 'script_description_generator')
			)
		)
		{
			return $result;
		}

		$maxBytes = 60000;
		$originalBytes = strlen($requestText);
		if ($originalBytes <= $maxBytes)
		{
			return $result;
		}

		$marker = sprintf("\n\n[TRUNCATED FOR HISTORY: original %d bytes]", $originalBytes);
		$truncated = mb_strcut($requestText, 0, $maxBytes - strlen($marker), 'UTF-8') . $marker;

		$result->modifyFields(['REQUEST_TEXT' => $truncated]);

		return $result;
	}
	//endregion

	// region Activity
	public static function onAfterCallActivityAdd(array $activityFields): void
	{
		if (
			VoxImplantManager::isActivityBelongsToVoximplant($activityFields)
			&& Call::hasRecordings($activityFields)
		)
		{
			self::registerCallActivityWithAudioRecordingEvent($activityFields);
		}

		if (AutoLauncher::isEnabled())
		{
			(new AutoLauncher())->run(AutoLauncher\BaseChannelAutoStartStrategy::OPERATION_ADD, $activityFields);
		}
	}

	public static function onAfterCallActivityUpdate(array $changedFields, array $oldFields, array $newFields): void
	{
		if (
			VoxImplantManager::isActivityBelongsToVoximplant($newFields)
			// if records were added
			&& !Call::hasRecordings($oldFields)
			&& Call::hasRecordings($newFields)
		)
		{
			self::registerCallActivityWithAudioRecordingEvent($newFields);
		}

		if (AutoLauncher::isEnabled())
		{
			(new AutoLauncher())->run(AutoLauncher\BaseChannelAutoStartStrategy::OPERATION_UPDATE, $newFields, $changedFields);
		}
	}

	public static function onAfterRepeatSaleActivityAdd(array $activityFields): void
	{
		$activityId = (int)($activityFields['ID'] ?? 0);
		if ($activityId <= 0)
		{
			return;
		}

		$providerId = (string)($activityFields['PROVIDER_ID'] ?? '');
		if ($providerId !== RepeatSale::getId())
		{
			return;
		}

		$isAiEnabled = AIManager::isAiCallProcessingEnabled()
			&& AIManager::isEnabledInGlobalSettings(GlobalSetting::RepeatSale)
		;
		if (!$isAiEnabled)
		{
			return; // AI is disabled in global settings
		}

		$isAutoStartPossible = BaasManager::hasPackage();
		if (!$isAutoStartPossible)
		{
			return;
		}

		$isAiAutoStartEnabled = (bool)($activityFields['PROVIDER_PARAMS']['IS_AI_AUTO_START_ENABLED'] ?? false);
		if ($isAiAutoStartEnabled)
		{
			$job = JobRepository::getInstance()->getFillRepeatSaleTipsByActivity($activityId);
			if ($job)
			{
				return; // job already exists in 'b_crm_ai_queue' table
			}

			AiQueueBufferController::getInstance()->add(
				AiQueueBufferItem::createFromEntityFields([
					'PROVIDER_ID' => FillRepeatSaleTipsProvider::getId(),
					'PROVIDER_DATA' => [
						'activityId' => $activityId,
					]
				])
			);
		}
	}

	public static function onAfterEmailActivityAdd(array $activityFields): void
	{
		if (AutoLauncher::isEnabled())
		{
			(new AutoLauncher())->run(AutoLauncher\BaseChannelAutoStartStrategy::OPERATION_ADD, $activityFields);
		}
	}

	public static function onAfterOpenLineActivityComplete(array $changedFields, array $newFields): void
	{
		if (AutoLauncher::isEnabled())
		{
			(new AutoLauncher())->run(AutoLauncher\BaseChannelAutoStartStrategy::OPERATION_COMPLETE, $newFields, $changedFields);
		}
	}
	// endregion

	//region Recycle bin
	public static function onItemMoveToBin(ItemIdentifier $target, ItemIdentifier $recycleBinItem): void
	{
		QueueTable::deletePending($target);

		QueueTable::rebind($target, $recycleBinItem);
	}

	public static function onItemDelete(ItemIdentifier $target): void
	{
		QueueTable::deleteAllByItem($target);
	}

	public static function onItemRestoreFromRecycleBin(ItemIdentifier $target, ItemIdentifier $recycleBinItem): void
	{
		QueueTable::rebind($recycleBinItem, $target);
	}
	// endregion

	private static function isJobProcessable(?EO_Queue $job): bool
	{
		if (!$job)
		{
			return false;
		}

		if ($job->requireExecutionStatus() !== QueueTable::EXECUTION_STATUS_PENDING)
		{
			AIManager::logger()->debug(
				'{date}: Job is not in PENDING status: {job}' . PHP_EOL,
				[
					'job' => $job->collectValues(fieldsMask: FieldTypeMask::FLAT),
				],
			);

			return false;
		}

		if (in_array($job->requireEntityTypeId(), CCrmOwnerType::getAllSuspended(), true))
		{
			AIManager::logger()->debug(
				'{date}: Job entity is suspended: {job}' . PHP_EOL,
				['job' => $job->collectValues(fieldsMask: FieldTypeMask::FLAT)],
			);

			return false;
		}

		return true;
	}

	private static function getValidJobHash(Event $event): ?string
	{
		$hash = $event->getParameter('queue');

		return is_string($hash) && !empty($hash) ? $hash : null;
	}

	private static function findQueueJobForEvent(Event $event, string $hash): ?EO_Queue
	{
		$retryJob = self::resolveGenerateCallScriptRetryJob($event, $hash);
		if ($retryJob !== false)
		{
			return $retryJob;
		}

		$job = QueueTable::query()->setSelect(['*'])->where('HASH', $hash)->fetchObject();

		return self::isStaleGenerateCallScriptAttempt($event, $job) ? null : $job;
	}

	/**
	 * @return EO_Queue|false|null False means that the event does not belong to a retry attempt.
	 */
	private static function resolveGenerateCallScriptRetryJob(Event $event, string $hash): EO_Queue|false|null
	{
		$engine = $event->getParameter('engine');
		if (!$engine instanceof IEngine)
		{
			return false;
		}

		$context = $engine->getContext();
		if ($context->getContextId() !== GenerateCallScriptFromDialog::CONTEXT_ID)
		{
			return false;
		}

		$parameters = $context->getParameters();
		$additionalInfo = is_array($parameters) ? ($parameters['additionalInfo'] ?? null) : null;
		if (
			!is_array($additionalInfo)
			|| (
				!array_key_exists('jobId', $additionalInfo)
				&& !array_key_exists('previousHash', $additionalInfo)
			)
		)
		{
			return false;
		}

		$jobId = $additionalInfo['jobId'] ?? null;
		$previousHash = $additionalInfo['previousHash'] ?? null;
		$attempt = $additionalInfo['callScriptAttempt'] ?? null;
		$target = is_array($parameters) ? ($parameters['target'] ?? null) : null;
		$entityTypeId = is_array($target) ? ($target['ENTITY_TYPE_ID'] ?? null) : null;
		$entityId = is_array($target) ? ($target['ENTITY_ID'] ?? null) : null;
		$userId = is_array($parameters) ? ($parameters['userId'] ?? null) : null;
		$parentJobId = is_array($parameters) ? ($parameters['parentJobId'] ?? null) : null;
		if (
			!is_int($jobId)
			|| $jobId <= 0
			|| !is_string($previousHash)
			|| $previousHash === ''
			|| !is_int($attempt)
			|| !is_int($entityTypeId)
			|| !CCrmOwnerType::isCorrectEntityTypeId($entityTypeId)
			|| !is_int($entityId)
			|| $entityId <= 0
			|| !is_int($userId)
			|| (!is_int($parentJobId) && $parentJobId !== null)
		)
		{
			return null;
		}

		$targetIdentifier = new ItemIdentifier($entityTypeId, $entityId);
		$connection = Application::getConnection();
		$lockName = GenerateCallScriptFromDialog::getEventLockNameForTarget($targetIdentifier);
		while (!$connection->lock($lockName, 1))
		{
		}

		try
		{
			$job = self::findJobOnPrimary($jobId);
			if (
				!$job
				|| (int)$job->requireTypeId() !== GenerateCallScriptFromDialog::TYPE_ID
				|| $job->requireEntityTypeId() !== $entityTypeId
				|| $job->requireEntityId() !== $entityId
				|| $job->requireUserId() !== $userId
				|| $job->requireParentId() !== (int)$parentJobId
				|| $job->requireExecutionStatus() !== QueueTable::EXECUTION_STATUS_PENDING
				|| $attempt !== $job->requireRetryCount() + 1
			)
			{
				return null;
			}

			if ($job->requireHash() === $previousHash)
			{
				$saveResult = QueueTable::update($jobId, ['HASH' => $hash]);
				if (!$saveResult->isSuccess())
				{
					return null;
				}

				return self::findJobOnPrimary($jobId);
			}

			return $job->requireHash() === $hash ? $job : null;
		}
		finally
		{
			$connection->unlock($lockName);
		}
	}

	private static function isStaleGenerateCallScriptAttempt(Event $event, ?EO_Queue $job): bool
	{
		if (!$job || (int)$job->requireTypeId() !== GenerateCallScriptFromDialog::TYPE_ID)
		{
			return false;
		}

		$engine = $event->getParameter('engine');
		if (!$engine instanceof IEngine)
		{
			return false;
		}

		$context = $engine->getContext();
		$parameters = $context->getParameters();
		$attempt = is_array($parameters)
			? ($parameters['additionalInfo']['callScriptAttempt'] ?? null)
			: null;

		return $context->getContextId() === GenerateCallScriptFromDialog::CONTEXT_ID
			&& is_int($attempt)
			&& $attempt !== $job->requireRetryCount() + 1;
	}

	private static function findJobOnPrimary(int $jobId): ?EO_Queue
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return QueueTable::query()
				->setSelect(['*'])
				->where('ID', $jobId)
				->setLimit(1)
				->fetchObject()
			;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private static function getQueueJobExecuteResult(Event $event, EO_Queue $job): ?Result
	{
		$operationClass = ServiceLocator::getInstance()->get(OperationRegistry::class)->getByTypeId((int)$job->requireTypeId());
		if ($operationClass === null)
		{
			return null;
		}

		return $operationClass::onQueueJobExecute($event, $job);
	}

	private static function extractScenarioNameFromEngineContext(Event $event): ?string
	{
		$engine = $event->getParameter('engine');
		if (!($engine instanceof IEngine))
		{
			return null;

		}

		$context = $engine->getContext();
		$scenario = $context->getParameters()['additionalInfo']['scenario'] ?? null;

		return is_string($scenario) && $scenario !== '' ? $scenario : null;
	}

	/**
	 * Recovers the manual FillFields target (the clicked entity) from the engine context.
	 * Rides the same `additionalInfo` channel as `scenario` (@see self::extractScenarioNameFromEngineContext),
	 * so a fresh manual launch keeps filling exactly the clicked entity across the async
	 * Transcribe/Summarize→FillFields boundary (ALG-01, single-target). Null for the auto path.
	 */
	private static function extractFillTargetFromEngineContext(Event $event): ?ItemIdentifier
	{
		// Single source of truth for the read side lives on AbstractOperation, which reuses it in its
		// error branches (onQueueJobExecute/onQueueJobFail) to badge the initiating entity (ERR-002/AC-030).
		return AbstractOperation::extractFillTargetFromEngineContext($event);
	}

	private static function extractContextExtraFromEngineContext(Event $event): array
	{
		$engine = $event->getParameter('engine');
		if (!($engine instanceof IEngine))
		{
			return [];
		}

		$additionalInfo = $engine->getContext()->getParameters()['additionalInfo'] ?? [];
		if (!is_array($additionalInfo))
		{
			return [];
		}

		$extra = [];
		foreach (['crmAiLaunch', 'crmAiLaunchVersion'] as $key)
		{
			if (array_key_exists($key, $additionalInfo))
			{
				$extra[$key] = $additionalInfo[$key];
			}
		}
		if (($additionalInfo['analyticsSource'] ?? null) === Dictionary::ELEMENT_DROP_MENU)
		{
			$extra['analyticsSource'] = Dictionary::ELEMENT_DROP_MENU;
		}
		if (array_key_exists('fillFieldsEntityAllowed', $additionalInfo))
		{
			$extra['fillFieldsEntityAllowed'] = (bool)$additionalInfo['fillFieldsEntityAllowed'];
		}
		if (($additionalInfo['manualCallAssessment'] ?? null) === true)
		{
			$extra['manualCallAssessment'] = true;
		}

		return $extra;
	}

	private static function registerCallActivityWithAudioRecordingEvent(array $activityFields): void
	{
		$nullSafeInt = static fn(array $input, string $key) => (int)($input[$key] ?? null);

		$originId = $activityFields['ORIGIN_ID'] ?? '';
		$callId = VoxImplantManager::extractCallIdFromOriginId($originId);

		$builder = (new CallActivityWithAudioRecordingEvent())
			->setActivityOwnerTypeId($nullSafeInt($activityFields, 'OWNER_TYPE_ID'))
			->setActivityId($nullSafeInt($activityFields, 'ID'))
			->setActivityDirection($nullSafeInt($activityFields, 'DIRECTION'))
			->setCallDuration(VoxImplantManager::getCallDuration($callId) ?? 0)
			->setTelephonyType(((new VoxImplant\Call($callId))->getTelephonyType()))
		;
		$builder->buildEvent()->send();
		// send the same analytics only with different TOOL and CATEGORY
		$builder
			->setTool(Dictionary::TOOL_CRM)
			->setCategory(Dictionary::CATEGORY_AI_OPERATIONS)
			->buildEvent()
			->send()
		;
	}
}
