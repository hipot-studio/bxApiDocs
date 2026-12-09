<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AiAgentGrid\Setup;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\AiAgent\Lifecycle\Service\SystemAiAgentResolver;
use Bitrix\Bizproc\Public\Command\AiAgent\Dto\SystemAiAgentActivationParameters;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * The preset values a caller may put into the setup wizard of a system agent before it opens. The registry
 * checks only the form of a value and the constant it lands in: what the value means (the report exists, the
 * parameter belongs to it, the period was recognized) is proven by the caller.
 */
final class SystemTemplatePresetRegistry
{
	public const DATA_CONSTANT_VALUES = 'constantValues';

	public const ERROR_PRESET_INVALID = 'AI_AGENT_SETUP_PRESET_INVALID';

	private const BI_DASHBOARD_SYSTEM_CODE = 'bitrix_ai_bi_dashboard';

	private const DASHBOARD_PRESET = 'dashboardId';
	private const PERIOD_PRESET = 'period';
	private const SCOPE_PRESET = 'scopeValues';

	private const DASHBOARD_CONSTANT = 'SetupTemplateActivity_XW6yGGCKct';
	private const PERIOD_CONSTANT = 'SetupTemplateActivity_PeriodBiDg';

	private const DASHBOARD_FIELD_TYPE = 'bi_dashboard';

	private const SETUP_CONSTANT_SOURCE = 'SetupTemplateActivity';

	private const PERIOD_SELECTOR = 'biconnector-digest-period';
	private const PERIOD_ENTITY = 'biconnector-digest-period';

	/**
	 * Scope parameter code of a report => the wizard field narrowing the report by it. The codes are the ones
	 * the fields are shown by (visibleWhen of the template), the entities are the ones their selectors search.
	 */
	private const SCOPE_FIELDS = [
		'workflow_template_id' => [
			'constant' => 'SetupTemplateActivity_uIFbBvk7lF',
			'selector' => 'biconnector-digest-scope-workflow-template',
			'entity' => 'bizproc-template',
		],
		'tasks_flows_flow_id' => [
			'constant' => 'SetupTemplateActivity_z49o5qsdAi',
			'selector' => 'biconnector-digest-scope-tasks-flow',
			'entity' => 'flow',
		],
	];

	private const PERIOD_RANGE_PREFIX = 'range:';
	private const PERIOD_CODE_PATTERN = '/^[a-z][a-z0-9_]*$/';
	private const PERIOD_RANGE_PATTERN = '/^range:(\d{4}-\d{2}-\d{2}):(\d{4}-\d{2}-\d{2})$/';
	private const DATE_FORMAT = 'Y-m-d';

	public function validate(string $systemCode, array $presetValues): Result
	{
		if ($systemCode !== self::BI_DASHBOARD_SYSTEM_CODE)
		{
			return $this->invalid();
		}

		foreach ($presetValues as $name => $value)
		{
			$isValid = match ($name)
			{
				self::DASHBOARD_PRESET => $this->isPositiveInt($value),
				self::PERIOD_PRESET => is_string($value) && $this->isPeriodValue($value),
				self::SCOPE_PRESET => is_array($value) && $this->isScopeValues($value),
				default => false,
			};

			if (!$isValid)
			{
				return $this->invalid();
			}
		}

		return new Result();
	}

	public function resolve(string $systemCode, array $presetValues, array $source): Result
	{
		$result = $this->validate($systemCode, $presetValues);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$declarations = $this->getConstantDeclarations($source);
		if (!$this->isDeclared($declarations, self::DASHBOARD_CONSTANT, self::DASHBOARD_FIELD_TYPE))
		{
			return $this->invalid();
		}

		$constantValues = [];
		if (array_key_exists(self::DASHBOARD_PRESET, $presetValues))
		{
			$constantValues[self::DASHBOARD_CONSTANT] = $presetValues[self::DASHBOARD_PRESET];
		}

		if (array_key_exists(self::PERIOD_PRESET, $presetValues))
		{
			$period = $presetValues[self::PERIOD_PRESET];
			if (
				!$this->isDeclared($declarations, self::PERIOD_CONSTANT, FieldType::ENTITYSELECTOR, self::PERIOD_SELECTOR)
				|| !$this->isPeriodOfDeclaration($period, $declarations[self::PERIOD_CONSTANT])
			)
			{
				return $this->invalid();
			}

			$constantValues[self::PERIOD_CONSTANT] = $this->toSelectorValue($period, self::PERIOD_ENTITY);
		}

		foreach ($presetValues[self::SCOPE_PRESET] ?? [] as $code => $value)
		{
			$field = self::SCOPE_FIELDS[$code];
			if (!$this->isDeclared($declarations, $field['constant'], FieldType::ENTITYSELECTOR, $field['selector']))
			{
				return $this->invalid();
			}

			$constantValues[$field['constant']] = $this->toSelectorValue((string)$value, $field['entity']);
		}

		return (new Result())->setData([self::DATA_CONSTANT_VALUES => $constantValues]);
	}

	private function isPositiveInt(mixed $value): bool
	{
		return is_int($value) && $value > 0;
	}

	/**
	 * A period is either a code of the manual list or a fixed range `range:YYYY-MM-DD:YYYY-MM-DD` with real
	 * dates, the start not after the end. Whether the code is on the list is known only from the template.
	 */
	private function isPeriodValue(string $value): bool
	{
		if (preg_match(self::PERIOD_RANGE_PATTERN, $value, $matches))
		{
			return $this->isDate($matches[1]) && $this->isDate($matches[2]) && $matches[1] <= $matches[2];
		}

		return !str_starts_with($value, self::PERIOD_RANGE_PREFIX) && preg_match(self::PERIOD_CODE_PATTERN, $value) === 1;
	}

	private function isDate(string $value): bool
	{
		$date = \DateTimeImmutable::createFromFormat('!' . self::DATE_FORMAT, $value);

		return $date !== false && $date->format(self::DATE_FORMAT) === $value;
	}

	private function isScopeValues(array $values): bool
	{
		foreach ($values as $code => $value)
		{
			if (!is_string($code) || !isset(self::SCOPE_FIELDS[$code]) || !$this->isPositiveInt($value))
			{
				return false;
			}
		}

		return true;
	}

	private function isPeriodOfDeclaration(string $period, array $declaration): bool
	{
		if (preg_match(self::PERIOD_RANGE_PATTERN, $period))
		{
			return true;
		}

		$options = $declaration['Options'] ?? null;

		return is_array($options) && array_key_exists($period, $options);
	}

	/**
	 * The shape the wizard stores a picked item in and reads a preselected one from.
	 */
	private function toSelectorValue(string $id, string $entityId): array
	{
		return ['id' => $id, 'entityId' => $entityId];
	}

	private function getConstantDeclarations(array $source): array
	{
		$sections = $source[SystemAiAgentResolver::DATA_SECTIONS] ?? null;
		$constantSection = is_array($sections)
			? ($sections[SystemAiAgentActivationParameters::SECTION_CONSTANTS] ?? null)
			: null;
		$declarations = is_array($constantSection)
			? ($constantSection[SystemAiAgentResolver::SECTION_DECLARATIONS] ?? null)
			: null;

		return is_array($declarations) ? $declarations : [];
	}

	private function isDeclared(array $declarations, string $constant, string $type, ?string $selectorId = null): bool
	{
		$declaration = $declarations[$constant] ?? null;

		return
			is_array($declaration)
			&& ($declaration['Type'] ?? null) === $type
			&& ($declaration['Source'] ?? null) === self::SETUP_CONSTANT_SOURCE
			&& ($selectorId === null || ($declaration['Settings']['selectorId'] ?? null) === $selectorId)
		;
	}

	private function invalid(): Result
	{
		return (new Result())->addError(new Error('System template setup preset is invalid', self::ERROR_PRESET_INVALID));
	}
}
