<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Enum;

use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

enum AiClientStatusMessage: string
{
	case HelpSearchProcessing1 = 'AIASSISTANT_HELP_SEARCH_PROCESSING_1_MSGVER_2';
	case HelpSearchProcessing2 = 'AIASSISTANT_HELP_SEARCH_PROCESSING_2_MSGVER_2';
	case HelpSearchProcessing3 = 'AIASSISTANT_HELP_SEARCH_PROCESSING_3_MSGVER_2';
	case HelpSearchProcessing4 = 'AIASSISTANT_HELP_SEARCH_PROCESSING_4_MSGVER_2';
	case HelpSearchProcessing5 = 'AIASSISTANT_HELP_SEARCH_PROCESSING_5_MSGVER_2';
	case HelpSearchProcessing6 = 'AIASSISTANT_HELP_SEARCH_PROCESSING_6_MSGVER_2';
	case ExecutorSetupProcessing1 = 'AIASSISTANT_EXECUTOR_SETUP_PROCESSING_1_MSGVER_2';
	case ExecutorSetupProcessing2 = 'AIASSISTANT_EXECUTOR_SETUP_PROCESSING_2_MSGVER_2';
	case ExecutorSetupProcessing3 = 'AIASSISTANT_EXECUTOR_SETUP_PROCESSING_3_MSGVER_2';
	case ExecutorSetupProcessing4 = 'AIASSISTANT_EXECUTOR_SETUP_PROCESSING_4_MSGVER_2';
	case SimpleReasoning1 = 'AIASSISTANT_SIMPLE_REASONING_1';
	case SimpleReasoning2 = 'AIASSISTANT_SIMPLE_REASONING_2';
	case SimpleReasoning3 = 'AIASSISTANT_SIMPLE_REASONING_3';
	case SimpleReasoning4 = 'AIASSISTANT_SIMPLE_REASONING_4';
	case SimpleReasoning5 = 'AIASSISTANT_SIMPLE_REASONING_5';
	case SimpleReasoning6 = 'AIASSISTANT_SIMPLE_REASONING_6';
	case SimpleReasoning7 = 'AIASSISTANT_SIMPLE_REASONING_7';
	case SimpleReasoning8 = 'AIASSISTANT_SIMPLE_REASONING_8';
	case SimpleReasoning9 = 'AIASSISTANT_SIMPLE_REASONING_9';
	case SimpleReasoning10 = 'AIASSISTANT_SIMPLE_REASONING_10';

	/** An untranslated code degrades to an empty string: callers treat it as "no text" and drop it. */
	public function getValue(): string
	{
		return Loc::getMessage($this->value) ?? '';
	}

	public static function tryFromName(string $name): ?static
	{
		foreach (static::cases() as $case)
		{
			if ($case->name === $name)
			{
				return $case;
			}
		}

		return null;
	}

	public static function getRandomByGroup(string $group): ?static
	{
		$cases = array_filter(static::cases(), function($case) use ($group) {
			return str_starts_with($case->name, $group);
		});

		if (empty($cases))
		{
			return null;
		}

		return $cases[array_rand($cases)];
	}

	/**
	 * @return string[] Ordered enum values of the group, in declaration order.
	 */
	public static function getValuesByGroup(string $group): array
	{
		$values = [];
		foreach (static::cases() as $case)
		{
			if (str_starts_with($case->name, $group))
			{
				$values[] = $case->value;
			}
		}

		return $values;
	}
}

