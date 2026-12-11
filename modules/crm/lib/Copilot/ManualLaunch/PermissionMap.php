<?php

declare(strict_types=1);

namespace Bitrix\Crm\Copilot\ManualLaunch;

use Bitrix\Crm\Integration\AI\Enum\GlobalSetting;
use Bitrix\Crm\Integration\AI\Operation;
use Bitrix\Crm\Security\Role\Manage\Permissions\BitrixGpt;

final class PermissionMap
{
	public const ORDER = ['TRANSCRIBE', 'SUMMARIZE', 'FILL_FIELDS', 'ASSESS_CALL', 'CREATE_ACTIVITY'];

	public static function forOperation(string $operation): ?string
	{
		return match ($operation)
		{
			Operation\TranscribeCallRecording::class => 'TRANSCRIBE',
			Operation\SummarizeCallTranscription::class => 'SUMMARIZE',
			Operation\FillItemFieldsFromCallTranscription::class => 'FILL_FIELDS',
			Operation\ScoreCall::class, Operation\ScoreCallV2::class,
			Operation\SelectCallScoreScript::class => 'ASSESS_CALL',
			Operation\AnalyzeCommunication::class => 'CREATE_ACTIVITY',
			default => null,
		};
	}

	public static function forScenario(string $scenario): ?string
	{
		return match ($scenario)
		{
			Operation\Scenario::TRANSCRIBE_RECORD_SCENARIO => 'TRANSCRIBE',
			Operation\Scenario::SUMMARIZE_SCENARIO => 'SUMMARIZE',
			Operation\Scenario::FILL_FIELDS_SCENARIO => 'FILL_FIELDS',
			Operation\Scenario::CALL_SCORING_SCENARIO, Operation\Scenario::CALL_SCORING_V2_SCENARIO,
			Operation\Scenario::SELECT_CALL_SCORING_SCRIPT_SCENARIO => 'ASSESS_CALL',
			Operation\Scenario::ANALYZE_COMMUNICATION_SCENARIO => 'CREATE_ACTIVITY',
			default => null,
		};
	}

	public static function setting(string $permission): ?GlobalSetting
	{
		return match ($permission)
		{
			'SUMMARIZE' => GlobalSetting::Summarize,
			'FILL_FIELDS' => GlobalSetting::FillItemFromCall,
			'ASSESS_CALL' => GlobalSetting::CallAssessment,
			'CREATE_ACTIVITY' => GlobalSetting::AnalyzeCommunication,
			default => null,
		};
	}

	public static function ordered(array $permissions): array
	{
		return array_values(array_intersect(self::ORDER, $permissions));
	}

	public static function operationForType(int $typeId): ?string
	{
		return match ($typeId)
		{
			Operation\TranscribeCallRecording::TYPE_ID => Operation\TranscribeCallRecording::class,
			Operation\SummarizeCallTranscription::TYPE_ID => Operation\SummarizeCallTranscription::class,
			Operation\FillItemFieldsFromCallTranscription::TYPE_ID
				=> Operation\FillItemFieldsFromCallTranscription::class,
			Operation\ScoreCall::TYPE_ID => Operation\ScoreCall::class,
			Operation\ScoreCallV2::TYPE_ID => Operation\ScoreCallV2::class,
			Operation\SelectCallScoreScript::TYPE_ID => Operation\SelectCallScoreScript::class,
			Operation\AnalyzeCommunication::TYPE_ID => Operation\AnalyzeCommunication::class,
			default => null,
		};
	}

	public static function describe(string $permission): array
	{
		$definition = match ($permission)
		{
			'TRANSCRIBE' => new BitrixGpt\Transcribe(),
			'SUMMARIZE' => new BitrixGpt\Summarize(),
			'FILL_FIELDS' => new BitrixGpt\FillFields(),
			'ASSESS_CALL' => new BitrixGpt\AssessCall(),
			'CREATE_ACTIVITY' => new BitrixGpt\CreateActivity(),
		};

		return ['id' => $permission, 'name' => $definition->name() ?: $permission];
	}
}
