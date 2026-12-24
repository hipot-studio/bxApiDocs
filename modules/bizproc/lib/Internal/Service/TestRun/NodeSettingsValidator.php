<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TestRun;

use Bitrix\Bizproc\Internal\Service\DocumentField\FieldValueFormatter;
use Bitrix\Bizproc\Public\Service\TestRun\ErrorCode;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Checks a settings item chosen by the author against the node as it is in the draft, by the rule of
 * {@see NodeModePolicy}, and brings it to the form the plan is built from.
 */
final class NodeSettingsValidator
{
	public const ERROR_MODE_UNAVAILABLE = 'mode_unavailable';
	public const ERROR_INVALID_FIELDS = 'invalid_fields';
	public const ERROR_PIN_PORT_REQUIRED = 'pin_port_required';

	public function __construct(
		private readonly NodeDecisionBuilder $builder = new NodeDecisionBuilder(),
		private readonly TestFieldCatalog $catalog = new TestFieldCatalog(),
	)
	{
	}

	/**
	 * @param array{mode?: mixed, overrides?: mixed, pin?: mixed}|null $settings
	 * @param int $userId the editor the test data are checked by, as publishing checks the properties
	 * @return Result data `settings`: {mode, overrides?, pin?: {values, portId}} with the values converted
	 */
	public function validate(
		array $node,
		?array $description,
		?array $settings,
		array $documentType,
		bool $pinEnabled,
		int $userId,
	): Result
	{
		$mode = $settings['mode'] ?? null;
		if ($settings === null || $mode === NodeModePolicy::MODE_EXECUTE)
		{
			return self::valid($settings === null ? null : ['mode' => NodeModePolicy::MODE_EXECUTE]);
		}

		[$fields, $modes] = $this->fieldsAndModesOf($node, $description, $documentType, $pinEnabled);
		if (
			(new NodeModePolicy())->rowKindOf($node, $description) !== NodeModePolicy::ROW_ROW
			|| !in_array($mode, $modes['modes'], true)
		)
		{
			return self::invalid(self::ERROR_MODE_UNAVAILABLE);
		}

		return match ($mode)
		{
			NodeModePolicy::MODE_SKIP => self::valid(['mode' => $mode]),
			NodeModePolicy::MODE_TEST => $this->validateTest(
				$node,
				$settings['overrides'] ?? [],
				array_column($fields, 'property', 'name'),
				$documentType,
				$userId,
			),
			NodeModePolicy::MODE_PIN => $this->validatePin(
				is_array($settings['pin'] ?? null) ? $settings['pin'] : [],
				$modes['pinPorts'] ?? [],
				$node,
				$documentType,
			),
		};
	}

	/**
	 * The stored item of the activity is brought to the current format first, {@see NodeSettingsFormat}.
	 *
	 * @param array{type?: mixed, schema?: mixed, settings?: mixed}|null $item
	 * @return Result data as of {@see self::validate()} and `isNew`, `notMigrated` of the format
	 */
	public function validateStored(
		array $node,
		?array $description,
		?array $item,
		array $documentType,
		bool $pinEnabled,
		int $userId,
	): Result
	{
		[, $modes] = $this->fieldsAndModesOf($node, $description, $documentType, $pinEnabled);
		$normalized = NodeSettingsFormat::normalize($item, (string)($node['Type'] ?? ''), $modes['modes']);
		$result = $this->validate(
			$node,
			$description,
			$normalized['settings'],
			$documentType,
			$pinEnabled,
			$userId,
		);

		return $result->isSuccess()
			? $result->setData([
				...$result->getData(),
				'isNew' => $normalized['isNew'],
				'notMigrated' => $normalized['notMigrated'],
			])
			: $result
		;
	}

	/**
	 * @param list<array> $nodes
	 */
	public static function prefetchUsersOf(array $nodes): void
	{
		FieldValueFormatter::prefetchUsers(array_column($nodes, 'Properties'));
	}

	/** @return array{0: list<array>, 1: array} the fields of the test data and {@see NodeModePolicy::modesOf()} */
	public function fieldsAndModesOf(array $node, ?array $description, array $documentType, bool $pinEnabled): array
	{
		$fields = $this->catalog->fieldsOf((string)($node['Type'] ?? ''), $node, $documentType);
		$modes = (new NodeModePolicy())->modesOf(
			$node,
			$description,
			$this->builder->portsOf($node),
			$fields !== [],
			$this->builder->outputsOf($node) !== [],
			$pinEnabled,
			(new SafetyPolicy())->canRunTask(SafetyPolicy::taskCallbacks(), $documentType),
		);

		return [$fields, $modes];
	}

	private function validateTest(
		array $node,
		mixed $overrides,
		array $properties,
		array $documentType,
		int $userId,
	): Result
	{
		$converted = $this->convert($documentType, $properties, $overrides);
		if (!$converted->isSuccess())
		{
			return $converted;
		}

		$values = $converted->getData()['values'];
		foreach ($values as $name => $value)
		{
			$values[$name] = $value ?? (($properties[$name]['Multiple'] ?? false) ? [] : '');
		}

		$refused = array_values(array_unique([
			...$this->refusedByPolicy($node, $values, $documentType),
			...$this->refusedByActivity($node, $values, $documentType, $userId),
		]));

		return $refused === []
			? self::valid(['mode' => NodeModePolicy::MODE_TEST, 'overrides' => $values])
			: self::invalid(self::ERROR_INVALID_FIELDS, $refused)
		;
	}

	/** @return list<string> the overrides the plan refuses to the task, {@see SafetyPolicy::secureTaskOverlay()} */
	private function refusedByPolicy(array $node, array $values, array $documentType): array
	{
		$type = (string)($node['Type'] ?? '');
		$policy = new SafetyPolicy();
		if ($policy->canSkip($type))
		{
			return [];
		}

		return $policy->refusedTaskOverlayOf($this->catalog->propertiesOf($type, $node, $documentType, $values));
	}

	/**
	 * An empty value is the author's choice to clear the field for the run, so only the filled ones are judged.
	 *
	 * @return list<string> the filled overrides the activity refuses to the editor
	 */
	private function refusedByActivity(array $node, array $values, array $documentType, int $userId): array
	{
		$filled = array_filter($values, static fn(mixed $value): bool => !\CBPHelper::isEmptyValue($value));
		if ($filled === [])
		{
			return [];
		}

		$type = (string)($node['Type'] ?? '');
		$properties = $this->catalog->propertiesOf($type, $node, $documentType, $filled);
		$errors = \CBPActivity::callStaticMethod(
			$type,
			'ValidateProperties',
			[[...(array)($node['Properties'] ?? []), ...$properties], new \CBPWorkflowTemplateUser($userId)],
		);
		$refused = array_intersect(array_column(is_array($errors) ? $errors : [], 'parameter'), array_keys($filled));

		return array_values(array_unique(array_map('strval', $refused)));
	}

	/** @param list<array{id: string, title: string}> $ports the routes the node may be pinned by */
	private function validatePin(array $pin, array $ports, array $node, array $documentType): Result
	{
		try
		{
			$port = $this->builder->chosenPortOf($ports, $pin['portId'] ?? null);
		}
		catch (ArgumentException)
		{
			return self::invalid(self::ERROR_PIN_PORT_REQUIRED);
		}

		$outputs = array_column($this->builder->outputsOf($node), null, 'Id');
		$converted = $this->convert($documentType, $outputs, $pin['values'] ?? []);

		return $converted->isSuccess()
			? self::valid([
				'mode' => NodeModePolicy::MODE_PIN,
				'pin' => ['values' => $converted->getData()['values'], 'portId' => $port['id'] ?? null],
			])
			: $converted
		;
	}

	private function convert(array $documentType, array $properties, mixed $values): Result
	{
		if (!is_array($values))
		{
			return self::invalid(self::ERROR_INVALID_FIELDS, []);
		}

		$converted = (new FieldLiteralConverter())->convert($documentType, $properties, $values);
		if ($converted->isSuccess())
		{
			return $converted;
		}

		return self::invalid(self::ERROR_INVALID_FIELDS, $converted->getErrors()[0]->getCustomData()['fields'] ?? []);
	}

	private static function valid(?array $settings): Result
	{
		return (new Result())->setData(['settings' => $settings]);
	}

	/** @param list<string>|null $fields */
	private static function invalid(string $code, ?array $fields = null): Result
	{
		return (new Result())->addError(new Error(
			ErrorCode::InvalidValues->getMessage(),
			$code,
			$fields === null ? null : ['fields' => $fields],
		));
	}
}
