<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\TemplateBlock;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

final class TemplateBlockDefinition
{
	public const INPUT_OBJECT = 'TemplateBlockInput';

	private function __construct(private readonly array $data)
	{}

	public static function fromArray(array $data, ?string $purpose = null): self
	{
		self::requireString($data, 'Id', false);
		self::requireString($data, 'Title');
		if (array_key_exists('Description', $data))
		{
			self::requireString($data, 'Description');
		}
		foreach (['Children', 'Links', 'Contract'] as $key)
		{
			self::requireArray($data, $key);
		}
		self::validateChildren($data['Children']);
		foreach ($data['Links'] as $link)
		{
			if (!is_array($link))
			{
				throw new ArgumentException('Invalid template block link', 'Links');
			}
			self::requireString($link, 0, false);
			self::requireString($link, 1, false);
		}

		$contract = $data['Contract'];
		foreach (['ControlInputs', 'ControlOutputs', 'Inputs', 'Outputs'] as $key)
		{
			self::requireArray($contract, $key);
		}
		self::validatePorts($contract['ControlInputs'], 'i', 'Targets', $purpose, $data['Id']);
		self::validatePorts($contract['ControlOutputs'], 'o', 'Sources', $purpose, $data['Id']);
		self::validateFields($contract['Inputs'], 'In');
		self::validateFields($contract['Outputs'], 'Out');
		foreach ($contract['ControlInputs'] as $port)
		{
			self::validateInputPort($contract, $port['Id'], $data['Id']);
		}

		foreach ($contract['ControlOutputs'] as $port)
		{
			self::validateOutputPort($contract, $port['Id'], $data['Id'], $purpose);
		}

		if ($purpose !== null && $purpose !== 'transition')
		{
			self::validateEndpoints($data);
		}
		if ($purpose === 'publication')
		{
			foreach (self::exitConflicts($contract) as $conflict)
			{
				throw self::endpointException(Loc::getMessage('BIZPROC_TEMPLATE_BLOCK_CONTROL_EXIT_SHARED'),
					'Sources', $data['Id'], $conflict['portIds'][1], $conflict['endpoint']);
			}
		}

		return new self($data);
	}

	/**
	 * Lists inner exits that lead to more than one block output: materialization maps an exit to one output only.
	 *
	 * @param array $contract Definition contract.
	 * @return list<array{endpoint: string, portIds: list<string>}> Conflicts in contract order.
	 */
	public static function exitConflicts(array $contract): array
	{
		$owners = [];
		foreach ($contract['ControlOutputs'] ?? [] as $port)
		{
			if (!is_array($port) || !is_string($port['Id'] ?? null) || !is_array($port['Sources'] ?? null))
			{
				continue;
			}
			foreach ($port['Sources'] as $endpoint)
			{
				if (is_string($endpoint) && !in_array($port['Id'], $owners[$endpoint] ?? [], true))
				{
					$owners[$endpoint][] = $port['Id'];
				}
			}
		}
		$conflicts = [];
		foreach ($owners as $endpoint => $portIds)
		{
			if (count($portIds) > 1)
			{
				$conflicts[] = ['endpoint' => (string)$endpoint, 'portIds' => $portIds];
			}
		}

		return $conflicts;
	}

	public function getId(): string
	{
		return $this->data['Id'];
	}

	public function getTitle(): string
	{
		return $this->data['Title'];
	}

	public function getDescription(): string
	{
		return $this->data['Description'] ?? '';
	}

	public function getChildren(): array
	{
		return $this->data['Children'];
	}

	public function getLinks(): array
	{
		return $this->data['Links'];
	}

	public function getContract(): array
	{
		return $this->data['Contract'];
	}

	public function toArray(): array
	{
		return $this->data;
	}

	public static function nextInputId(array $contract): string
	{
		return self::nextId($contract['Inputs'] ?? [], 'In');
	}

	/**
	 * Validates one input rule and returns the control port with its original key presence.
	 *
	 * @param array $contract Definition contract.
	 * @param string $portId Control input ID.
	 * @param string $definitionId Definition ID for error addresses.
	 * @return array Validated control input.
	 */
	public static function validateInputPort(array $contract, string $portId, string $definitionId = ''): array
	{
		$port = null;
		foreach ($contract['ControlInputs'] ?? [] as $candidate)
		{
			if (is_array($candidate) && ($candidate['Id'] ?? null) === $portId)
			{
				$port = $candidate;

				break;
			}
		}
		if ($port === null)
		{
			throw self::inputRuleException('Unknown template block input port', $definitionId, $portId);
		}
		if (!array_key_exists('Inputs', $port))
		{
			return $port;
		}
		if (!is_array($port['Inputs']))
		{
			throw self::inputRuleException('Template block input rule must be a map', $definitionId, $portId);
		}
		foreach ($port['Inputs'] as $id => $settings)
		{
			if (!is_string($id) || !is_array($contract['Inputs'][$id] ?? null))
			{
				throw self::inputRuleException('Unknown template block input field', $definitionId, $portId, (string)$id);
			}
			if (
				!is_array($settings)
				|| array_diff(array_keys($settings), ['Required', 'Default']) !== []
				|| (array_key_exists('Required', $settings)
					&& !in_array($settings['Required'], [true, false, 'Y', 'N', 1, 0, '1', '0'], true))
			)
			{
				throw self::inputRuleException('Invalid template block input settings', $definitionId, $portId, $id);
			}
		}

		return $port;
	}

	private static function inputRuleException(
		string $message,
		string $definitionId,
		string $portId,
		string $fieldId = '',
	): ArgumentException
	{
		return new class($message, $definitionId, $portId, $fieldId) extends ArgumentException {
			private readonly array $issue;

			public function __construct(string $message, string $definitionId, string $portId, string $fieldId)
			{
				parent::__construct($message, 'Inputs');
				$this->issue = [
					'code' => 'TemplateBlockInputRule',
					'message' => $message,
					'parameter' => 'ControlInputs.' . $portId . '.Inputs' . ($fieldId === '' ? '' : '.' . $fieldId),
					'definitionId' => $definitionId,
					'portId' => $portId,
					'fieldId' => $fieldId,
				];
			}

			public function getErrors(): array
			{
				return [$this->issue];
			}
		};
	}

	/** Validates effective output sources without changing the authoring rule shape. */
	public static function validateOutputPort(
		array $contract,
		string $portId,
		string $definitionId = '',
		?string $purpose = null,
	): array
	{
		$port = null;
		foreach ($contract['ControlOutputs'] ?? [] as $candidate)
		{
			if (is_array($candidate) && ($candidate['Id'] ?? null) === $portId)
			{
				$port = $candidate;

				break;
			}
		}
		if ($port === null)
		{
			throw self::outputRuleException('Unknown template block output port', $definitionId, $portId);
		}
		$explicit = array_key_exists('Outputs', $port);
		$fields = $explicit ? $port['Outputs'] : ($contract['Outputs'] ?? []);
		if (!is_array($fields))
		{
			throw self::outputRuleException('Template block output rule must be a map', $definitionId, $portId);
		}
		foreach ($fields as $id => $settings)
		{
			if (!is_string($id) || !is_array($contract['Outputs'][$id] ?? null))
			{
				throw self::outputRuleException('Unknown template block output field',
					$definitionId, $portId, (string)$id);
			}
			if (!is_array($settings) || ($explicit && array_diff(array_keys($settings), ['Source']) !== []))
			{
				throw self::outputRuleException('Invalid template block output settings', $definitionId, $portId, $id);
			}
			$missing = !array_key_exists('Source', $settings) || $settings['Source'] === '';
			if ($missing && in_array($purpose, ['structuralDraft', 'transition'], true))
			{
				continue;
			}
			if ($missing || !is_string($settings['Source']) || preg_match(\CBPActivity::ValuePattern, $settings['Source']) !== 1)
			{
				throw self::outputRuleException('Template block output must have a field expression',
					$definitionId, $portId, $id, 'Source');
			}
		}

		return $port;
	}

	private static function outputRuleException(
		string $message,
		string $definitionId,
		string $portId,
		string $fieldId = '',
		string $parameter = '',
	): ArgumentException
	{
		return new class($message, $definitionId, $portId, $fieldId, $parameter) extends ArgumentException {
			private readonly array $issue;

			public function __construct(
				string $message,
				string $definitionId,
				string $portId,
				string $fieldId,
				string $parameter,
			)
			{
				parent::__construct($message, 'Outputs');
				$this->issue = [
					'code' => 'TemplateBlockOutputRule',
					'message' => $message,
					'parameter' => 'ControlOutputs.' . $portId . '.Outputs'
						. ($fieldId === '' ? '' : '.' . $fieldId)
						. ($parameter === '' ? '' : '.' . $parameter),
					'definitionId' => $definitionId,
					'portId' => $portId,
					'fieldId' => $fieldId,
				];
			}

			public function getErrors(): array
			{
				return [$this->issue];
			}
		};
	}

	public static function nextOutputId(array $contract): string
	{
		return self::nextId($contract['Outputs'] ?? [], 'Out');
	}

	private static function nextId(array $fields, string $prefix): string
	{
		$maximum = 0;
		foreach (array_keys($fields) as $id)
		{
			if (preg_match('/^' . $prefix . '_([0-9]+)$/D', (string)$id, $match))
			{
				$maximum = max($maximum, (int)$match[1]);
			}
		}

		return $prefix . '_' . ($maximum + 1);
	}

	private static function validateChildren(array $children, bool $needsNode = true, array &$names = []): void
	{
		if (!array_is_list($children))
		{
			throw new ArgumentException('Template block children must be a list', 'Children');
		}
		foreach ($children as $child)
		{
			if (!is_array($child))
			{
				throw new ArgumentException('Invalid template block child', 'Children');
			}
			self::requireString($child, 'Name', false);
			self::requireString($child, 'Type', false);
			if (isset($names[$child['Name']]))
			{
				throw new ArgumentException('Duplicate template block activity name', 'Children');
			}
			$names[$child['Name']] = true;
			if (array_key_exists('Properties', $child))
			{
				self::requireArray($child, 'Properties');
			}
			if ($needsNode || array_key_exists('Node', $child))
			{
				self::requireArray($child, 'Node');
				self::requireString($child['Node'], 'id', false);
				self::requireString($child['Node'], 'type', false);
				self::requireArray($child['Node'], 'position');
				self::requireArray($child['Node'], 'dimensions');
			}
			if (array_key_exists('Children', $child))
			{
				self::requireArray($child, 'Children');
				self::validateChildren($child['Children'], false, $names);
			}
		}
	}

	private static function validatePorts(array $ports, string $prefix, string $endsKey, ?string $purpose, string $definitionId): void
	{
		if (!array_is_list($ports))
		{
			throw new ArgumentException('Template block control ports must be a list', $endsKey);
		}
		$ids = [];
		foreach ($ports as $port)
		{
			if (!is_array($port))
			{
				throw new ArgumentException('Invalid template block control port', $endsKey);
			}
			self::requireString($port, 'Id', false);
			self::requireString($port, 'Title');
			self::requireArray($port, $endsKey);
			if (preg_match('/^' . $prefix . '[0-9]+$/D', $port['Id']) !== 1 || isset($ids[$port['Id']]))
			{
				throw new ArgumentException('Invalid or duplicate template block control port ID', 'Id');
			}
			$ids[$port['Id']] = true;
			if (($port[$endsKey] === [] && !in_array($purpose, ['structuralDraft', 'transition'], true)) || !array_is_list($port[$endsKey]))
			{
				$messageKey = 'BIZPROC_TEMPLATE_BLOCK_CONTROL_ENDPOINTS_REQUIRED';
				if ($port[$endsKey] === [])
				{
					$messageKey = $prefix === 'i' ? 'BIZPROC_TEMPLATE_BLOCK_CONTROL_INPUT_TARGET_REQUIRED'
						: 'BIZPROC_TEMPLATE_BLOCK_CONTROL_OUTPUT_SOURCE_REQUIRED';
				}
				throw self::endpointException(Loc::getMessage($messageKey),
					$endsKey, $definitionId, $port['Id']);
			}
			foreach ($port[$endsKey] as $end)
			{
				if (!is_string($end) || preg_match('/^[^:]+:' . $prefix . '[0-9]+$/D', $end) !== 1)
				{
					throw self::endpointException(Loc::getMessage('BIZPROC_TEMPLATE_BLOCK_CONTROL_ENDPOINT_INVALID'),
						$endsKey, $definitionId, $port['Id']);
				}
			}
		}
	}

	public static function endpointExists(array $children, string $endpoint): bool
	{
		[$name, $port] = array_pad(explode(':', $endpoint, 2), 2, '');
		foreach ($children as $child)
		{
			if (($child['Name'] ?? '') === $name)
			{
				$direction = str_starts_with($port, 'i') ? 'input' : 'output';
				// Relation ports share the control iN/oN ids, so a collapse may route the contract through them.
				$types = [$direction, $direction . 'Relation'];
				$metadata = $child['Node']['ports'] ?? [];
				$ports = null;
				if (isset($metadata[$types[0]]) || isset($metadata[$types[1]]))
				{
					$ports = array_merge($metadata[$types[0]] ?? [], $metadata[$types[1]] ?? []);
				}
				elseif (array_is_list($metadata) && $metadata !== [])
				{
					$ports = array_filter($metadata, static fn(array $entry): bool =>
						in_array($entry['type'] ?? '', $types, true));
				}
				if ($ports !== null)
				{
					return in_array($port, array_column($ports, 'id'), true);
				}

				return in_array($port, ['i0', 'o0'], true);
			}
			if (self::endpointExists($child['Children'] ?? [], $endpoint))
			{
				return true;
			}
		}

		return false;
	}

	private static function validateEndpoints(array $data): void
	{
		foreach (['ControlInputs' => 'Targets', 'ControlOutputs' => 'Sources'] as $key => $endsKey)
		{
			foreach ($data['Contract'][$key] as $port)
			{
				foreach ($port[$endsKey] as $endpoint)
				{
					if (!self::endpointExists($data['Children'], $endpoint))
					{
						throw self::endpointException(Loc::getMessage('BIZPROC_TEMPLATE_BLOCK_ENDPOINT_NOT_FOUND'),
							$endsKey, $data['Id'], $port['Id']);
					}
				}
			}
		}
	}

	private static function endpointException(
		string $message, string $parameter, string $definitionId, string $portId, string $endpoint = '',
	): ArgumentException
	{
		return new class($message, $parameter, $definitionId, $portId, $endpoint) extends ArgumentException {
			private readonly array $issue;

			public function __construct(
				string $message,
				string $parameter,
				string $definitionId,
				string $portId,
				string $endpoint,
			)
			{
				parent::__construct($message, $parameter);
				$this->issue = ['code' => 'TemplateBlockEndpoint', 'message' => $message,
					'parameter' => $parameter, 'definitionId' => $definitionId, 'portId' => $portId]
					+ ($endpoint === '' ? [] : ['endpoint' => $endpoint]);
			}

			public function getErrors(): array
			{
				return [$this->issue];
			}
		};
	}

	private static function validateFields(array $fields, string $prefix): void
	{
		foreach ($fields as $id => $field)
		{
			if (preg_match('/^' . $prefix . '_[0-9]+$/D', (string)$id) !== 1 || !is_array($field))
			{
				throw new ArgumentException('Invalid template block data field ID or descriptor', $prefix);
			}
			self::requireString($field, 'Name');
			self::requireString($field, 'Type', false);
		}
	}

	private static function requireString(array $data, string|int $key, bool $allowsEmpty = true): void
	{
		if (!isset($data[$key]) || !is_string($data[$key]) || (!$allowsEmpty && $data[$key] === ''))
		{
			throw new ArgumentException('Expected a string in template block definition', (string)$key);
		}
	}

	private static function requireArray(array $data, string $key): void
	{
		if (!isset($data[$key]) || !is_array($data[$key]))
		{
			throw new ArgumentException('Expected an array in template block definition', $key);
		}
	}
}
