<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\Activity\BaseSettingsSummary;

use Bitrix\Bizproc\Activity\Dto\ContentBlockContext;
use Bitrix\Bizproc\FieldType;
use Bitrix\BizprocDesigner\Infrastructure\Dto\Activity\Complex\PortRuleDto;
use Bitrix\BizprocDesigner\Infrastructure\Dto\Activity\Complex\Rule\BaseSettingsExpressionDto;
use Bitrix\BizprocDesigner\Infrastructure\Dto\Activity\Complex\Rule\ConstructionDto;
use Bitrix\BizprocDesigner\Infrastructure\Dto\Activity\Complex\RuleDto;
use Bitrix\BizprocDesigner\Infrastructure\Enum\ConstructionType;
use Bitrix\BizprocDesigner\Internal\Service\Activity\BaseSettingsPayload;
use Bitrix\Main\Application;

/**
 * Summary of the values of the base settings of a node from the closed list ({@see SummaryCatalog}): what the
 * preview row shows in place of the verdict "filled in". Display-only: it is put on the unbound base-settings
 * construction on the read and save-rule paths and is never stored.
 *
 * A value is shown only by its caption from the property map. A value the map does not know, and an expression
 * in a field that takes none, is an `unresolved` item keeping only the captions found; an expression where the
 * form allows one is shown in its readable form, or is a `runtime` item. Neither an identifier nor `{=…}`
 * reaches the text of an item.
 */
final class BaseSettingsSummary
{
	private const VALUE_SEPARATOR = ', ';
	private const REACTION_MODE_ANY = 'any';
	private const REACTION_MODE_FIELDS = 'Fields';

	/**
	 * @param ?ContentBlockContext $context Context of the readable form of expressions, the same one the content
	 *     block of the rules is resolved against; null leaves every expression computed at run time.
	 * @param ?ValueResolver $callLine Caption of the call line; without it the item is left out.
	 * @param ?ValueResolver $schedule Schedule of the node; without it the item is left out.
	 */
	public function __construct(
		private readonly ?ContentBlockContext $context,
		private readonly SummaryCatalog $catalog = new SummaryCatalog(),
		private readonly ?ValueResolver $callLine = null,
		private readonly ?ValueResolver $schedule = null,
	) {}

	/**
	 * Puts the summary on every unbound base-settings construction of the rules of a node. The node-action proxy
	 * ones (a non-empty actionId) are another activity and get none.
	 *
	 * @param array<string, PortRuleDto> $portRuleDtoDictionary Rules of the node, mutated in place.
	 * @param ResolvedPropertiesMap $resolved Map of the host; the properties the trigger upgrade gave it fill in
	 *     what the values leave empty, as the form of the node shows them.
	 * @param array $hostValues Properties of the node hosting the rules, the map was built of.
	 * @param bool $overlayConstructionValues Whether the values of the construction itself win over the host:
	 *     a rule saved on its own carries the values just submitted, the node still carries the previous ones.
	 */
	public function applyToRules(
		array $portRuleDtoDictionary,
		ResolvedPropertiesMap $resolved,
		array $hostValues,
		array $documentType,
		bool $overlayConstructionValues,
	): void
	{
		$hostSummary = null;
		$isHostSummaryBuilt = false;

		foreach (self::collectUnboundBaseSettings($portRuleDtoDictionary) as $expression)
		{
			if ($overlayConstructionValues)
			{
				$values = array_replace($hostValues, BaseSettingsPayload::extractHostMergedProperties($expression));
				$expression->summary = $this->build(
					$resolved,
					self::fillUpgradeProperties($values, $resolved, $hostValues),
					$documentType,
				);

				continue;
			}

			if (!$isHostSummaryBuilt)
			{
				$hostSummary = $this->buildForHost($resolved, $hostValues, $documentType);
				$isHostSummaryBuilt = true;
			}
			$expression->summary = $hostSummary;
		}
	}

	/**
	 * The summary of the values the node itself carries: the one an unbound base-settings construction gets on
	 * the read path, also for the block the client seeds on open when the rules hold none yet.
	 *
	 * @param array $hostValues Properties of the node, the map was built of.
	 * @return list<SummaryItem>|null See {@see build()}.
	 */
	public function buildForHost(ResolvedPropertiesMap $resolved, array $hostValues, array $documentType): ?array
	{
		return $this->build(
			$resolved,
			self::fillUpgradeProperties($hostValues, $resolved, $hostValues),
			$documentType,
		);
	}

	/**
	 * A property the upgrade added to the map (set there, empty in the host) fills only an empty value, the way
	 * {@see \Bitrix\BizprocDesigner\Public\Service\Activity\TriggerUpgradeResolver::applyUpgradeProperties()}
	 * does: an explicit choice is kept.
	 */
	private static function fillUpgradeProperties(
		array $values,
		ResolvedPropertiesMap $resolved,
		array $hostValues,
	): array
	{
		foreach ($resolved->properties as $name => $value)
		{
			if (
				\CBPHelper::isEmptyValue($hostValues[$name] ?? null)
				&& \CBPHelper::isEmptyValue($values[$name] ?? null)
			)
			{
				$values[$name] = $value;
			}
		}

		return $values;
	}

	/**
	 * Whether the rules carry a construction {@see applyToRules()} puts the summary on: the caller skips building
	 * the property map without one.
	 *
	 * @param array<string, PortRuleDto> $portRuleDtoDictionary
	 */
	public static function hasUnboundBaseSettings(array $portRuleDtoDictionary): bool
	{
		return self::collectUnboundBaseSettings($portRuleDtoDictionary) !== [];
	}

	/**
	 * @return list<SummaryItem>|null Null for a node outside the list, for nothing to say, and for a failure,
	 *     which is logged: the row then keeps its verdict.
	 */
	public function build(ResolvedPropertiesMap $resolved, array $values, array $documentType): ?array
	{
		try
		{
			$items = $this->buildItems($resolved, $values, $documentType);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return null;
		}

		return $items === [] ? null : $items;
	}

	/** @return list<SummaryItem>|null */
	private function buildItems(ResolvedPropertiesMap $resolved, array $values, array $documentType): ?array
	{
		$fields = $this->catalog->getFields($resolved->activityType);
		if ($fields === null)
		{
			return null;
		}

		$items = [];
		$isAnyChange = false;
		foreach ($fields as $field)
		{
			$property = $resolved->map[$field['field']] ?? null;
			if (!is_array($property))
			{
				continue;
			}

			$value = $values[$field['field']] ?? null;
			$item = match ($field['kind'])
			{
				SummaryCatalog::KIND_REACTION_MODE => $this->buildReactionModeItem($property, $value),
				SummaryCatalog::KIND_CALL_LINE => $this->callLine?->resolve(
					$property,
					$values,
					$documentType,
					$resolved->map,
				),
				SummaryCatalog::KIND_SCHEDULE => $this->schedule?->resolve(
					$property,
					$values,
					$documentType,
					$resolved->map,
				),
				default => $isAnyChange && $field['field'] === self::REACTION_MODE_FIELDS
					? null
					: $this->buildPlainItem($property, $value, $this->resolveLabel($field['labelCode'], $property)),
			};

			if ($field['kind'] === SummaryCatalog::KIND_REACTION_MODE && $item !== null)
			{
				$isAnyChange = true;
			}

			if ($item !== null)
			{
				$items[] = $item;
			}
		}

		return $items;
	}

	/** Only the mode "any change" is an item: it stands in place of the fields, which it does not track. */
	private function buildReactionModeItem(array $property, mixed $value): ?SummaryItem
	{
		if ($value !== self::REACTION_MODE_ANY)
		{
			return null;
		}

		$label = $this->findOptionLabel($property, self::REACTION_MODE_ANY);

		return $label === null ? null : new SummaryItem('', $label, SummaryItemState::Value);
	}

	private function buildPlainItem(array $property, mixed $value, string $label): ?SummaryItem
	{
		$rawValues = $this->normalizeValues($value);
		if ($rawValues === [])
		{
			return null;
		}

		$captions = [];
		$state = SummaryItemState::Value;
		foreach ($rawValues as $rawValue)
		{
			[$caption, $valueState] = $this->resolveValue($property, $rawValue);
			$state = $state->worst($valueState);
			if ($caption !== null)
			{
				$captions[] = $caption;
			}
		}

		return new SummaryItem($label, implode(self::VALUE_SEPARATOR, $captions), $state);
	}

	/** @return array{0: ?string, 1: SummaryItemState} Caption of one value and its state. */
	private function resolveValue(array $property, mixed $value): array
	{
		if (!is_scalar($value))
		{
			return [null, SummaryItemState::Unresolved];
		}

		$value = (string)$value;
		if (\CBPActivity::isExpression($value))
		{
			// An expression is never matched against the options: a field that takes none can not be read.
			if (($property['AllowSelection'] ?? null) === false)
			{
				return [null, SummaryItemState::Unresolved];
			}

			$readable = $this->context?->readableExpressionResolver?->resolve($value);
			if (
				$readable !== null
				&& $readable->isFullyResolved
				&& trim($readable->text) !== ''
				&& !str_contains($readable->text, '{=')
			)
			{
				return [$readable->text, SummaryItemState::Value];
			}

			return [null, SummaryItemState::Runtime];
		}

		$caption = $this->findOptionLabel($property, $value);
		if ($caption === null && ($property['Type'] ?? null) === FieldType::DOCUMENT_TYPE && str_contains($value, '@'))
		{
			// A document type is stored as module@entity@type, its options are keyed by the type.
			$parts = explode('@', $value);
			$caption = $this->findOptionLabel($property, (string)end($parts));
		}

		return $caption === null ? [null, SummaryItemState::Unresolved] : [$caption, SummaryItemState::Value];
	}

	/**
	 * Both shapes of `Options` the maps use - `value => caption` and a list of `{value, name}` - and one level
	 * of groups.
	 */
	private function findOptionLabel(array $property, string $value): ?string
	{
		$options = $property['Options'] ?? null;
		if (!is_array($options))
		{
			return null;
		}

		return $this->findInOptions($options, $value, true);
	}

	private function findInOptions(array $options, string $value, bool $allowGroups): ?string
	{
		foreach ($options as $key => $option)
		{
			if (is_array($option))
			{
				if (array_key_exists('value', $option))
				{
					if ((string)$option['value'] === $value)
					{
						return $this->nonEmptyCaption($option['name'] ?? null);
					}

					continue;
				}

				$found = $allowGroups ? $this->findInOptions($option, $value, false) : null;
				if ($found !== null)
				{
					return $found;
				}

				continue;
			}

			if ((string)$key === $value)
			{
				return $this->nonEmptyCaption($option);
			}
		}

		return null;
	}

	private function nonEmptyCaption(mixed $caption): ?string
	{
		if (!is_scalar($caption))
		{
			return null;
		}

		$caption = trim((string)$caption);

		return $caption === '' ? null : $caption;
	}

	/** @return list<mixed> The values of a field without the empty ones; zero stays a value. */
	private function normalizeValues(mixed $value): array
	{
		$values = is_array($value) ? array_values($value) : [$value];

		return array_values(array_filter(
			$values,
			static fn(mixed $item): bool => $item !== null && $item !== '' && $item !== [],
		));
	}

	private function resolveLabel(?string $labelCode, array $property): string
	{
		if ($labelCode === null)
		{
			return '';
		}

		return $this->catalog->getLabel($labelCode) ?? (string)($property['Name'] ?? '');
	}

	/**
	 * The constructions {@see applyToRules()} puts the summary on.
	 *
	 * @return list<BaseSettingsExpressionDto>
	 */
	public static function collectUnboundBaseSettings(array $portRuleDtoDictionary): array
	{
		$expressions = [];
		foreach ($portRuleDtoDictionary as $portRuleDto)
		{
			if (!$portRuleDto instanceof PortRuleDto)
			{
				continue;
			}

			foreach ($portRuleDto->rules as $ruleDto)
			{
				if (!$ruleDto instanceof RuleDto)
				{
					continue;
				}

				foreach ($ruleDto->constructions as $construction)
				{
					if (
						$construction instanceof ConstructionDto
						&& $construction->constructionType === ConstructionType::BASE_SETTINGS
						&& $construction->expression instanceof BaseSettingsExpressionDto
						&& ($construction->expression->actionId ?? '') === ''
					)
					{
						$expressions[] = $construction->expression;
					}
				}
			}
		}

		return $expressions;
	}
}
