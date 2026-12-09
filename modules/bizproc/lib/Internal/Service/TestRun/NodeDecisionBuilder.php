<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TestRun;

use Bitrix\Bizproc\Activity\Enum\ActivityPortType;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\Button;
use Bitrix\Bizproc\Internal\Service\TestRun\Dto\ActivityDecision;
use Bitrix\Main\ArgumentException;

final class NodeDecisionBuilder
{
	public const MODE_PIN = 'pin';
	private const OUTPUT_PORT_PATTERN = '/^o(0|[1-9]\d*)$/';

	private readonly \Closure $describeNode;

	public function __construct(?\Closure $describeNode = null, private readonly SafetyPolicy $safetyPolicy = new SafetyPolicy())
	{
		$this->describeNode = $describeNode
			?? static fn(string $code): ?array => \CBPRuntime::getRuntime()->getActivityDescription($code);
	}

	/**
	 * @param array<string, array{type: string, schema: string, settings: ?array}> $nodeSettings the settings
	 * of the author by the keys of the activity paths
	 * @return array<string, ActivityDecision>
	 */
	public function build(
		array $template,
		int $ownerId = 0,
		array $taskCallbacks = [],
		array $documentType = [],
		array $nodeSettings = [],
	): array
	{
		$decisions = [];
		$roots = array_is_list($template) ? $template : [$template];
		foreach ($roots as $root)
		{
			if (!is_array($root))
			{
				continue;
			}
			foreach ((array)($root['Children'] ?? []) as $node)
			{
				if (is_array($node))
				{
					$this->addNode($node, [], $decisions, $ownerId, $taskCallbacks, $documentType, $nodeSettings);
				}
			}
		}

		return $decisions;
	}

	private function addNode(
		array $node,
		array $parentPath,
		array &$decisions,
		int $ownerId,
		array $taskCallbacks,
		array $documentType,
		array $nodeSettings,
	): void
	{
		$name = (string)($node['Name'] ?? '');
		if ($name === '')
		{
			return;
		}

		$path = [...$parentPath, $name];
		$type = (string)($node['Type'] ?? '');
		$description = ($this->describeNode)($type);
		$pin = is_array($description)
			? $this->pinOf($nodeSettings[ActivityDecision::key($path)] ?? null, $type, $description)
			: null
		;

		if ($pin !== null)
		{
			$decision = $this->buildPin($path, $node, $type, $description, $pin, $taskCallbacks, $documentType);
		}
		elseif (!is_array($description))
		{
			$decision = ActivityDecision::skip($path, 'missing activity description');
		}
		elseif (!array_key_exists('SIDE_EFFECT', $description))
		{
			$decision = ActivityDecision::execute($path);
		}
		elseif (
			!is_array($description['SIDE_EFFECT'])
			|| !$this->safetyPolicy->isValidDeclaration($description['SIDE_EFFECT'])
		)
		{
			$decision = ActivityDecision::skip($path, 'invalid side effect declaration');
		}
		else
		{
			$declaration = $description['SIDE_EFFECT'];
			$targets = array_column($declaration['targets'], 'id');
			$settings = $this->authorSettingsOf(
				$nodeSettings[ActivityDecision::key($path)] ?? null,
				$type,
				$declaration,
			);
			if ($settings !== null && !$this->safetyPolicy->isValidSettings($type, $declaration, $settings))
			{
				$decision = $this->refuse($type, $path, 'invalid test settings', $targets);
			}
			elseif (($settings['mode'] ?? $declaration['defaultMode']) === 'skip')
			{
				$decision = ActivityDecision::skip($path, 'external side effect', $targets);
			}
			elseif (
				!$this->safetyPolicy->isVerifiedTestActivity($type)
				|| !$this->safetyPolicy->canBuildSubstitution($declaration)
			)
			{
				$decision = ActivityDecision::skip($path, 'unsupported test substitution', $targets);
			}
			else
			{
				$decision = $this->buildSubstitution(
					$path,
					$node,
					$declaration,
					$targets,
					$ownerId,
					$settings['targets'] ?? [],
				);
				if (
					!$this->safetyPolicy->isSafeSubstitution(
						$type,
						$declaration,
						$decision->propertyOverlay,
						$taskCallbacks,
						$documentType,
					)
				)
				{
					$decision = $settings === null
						? throw new ArgumentException('Unsafe test substitution')
						: $this->refuse($type, $path, 'unsafe test settings', $targets)
					;
				}
			}
		}

		$decisions[$decision->pathKey()] = $decision;
		foreach ((array)($node['Children'] ?? []) as $child)
		{
			if (is_array($child))
			{
				$this->addNode($child, $path, $decisions, $ownerId, $taskCallbacks, $documentType, $nodeSettings);
			}
		}
	}

	private function authorSettingsOf(mixed $item, string $type, mixed $sideEffect): ?array
	{
		$isCurrent = is_array($item)
			&& ($item['type'] ?? null) === $type
			&& ($item['schema'] ?? null) === $this->safetyPolicy->settingsSchemaOf($type, $sideEffect)
		;

		return $isCurrent && is_array($item['settings'] ?? null) ? $item['settings'] : null;
	}

	/** @return array{values?: mixed, portId?: mixed}|null */
	private function pinOf(mixed $item, string $type, array $description): ?array
	{
		$settings = $this->authorSettingsOf($item, $type, $description['SIDE_EFFECT'] ?? null);

		return ($settings['mode'] ?? null) === self::MODE_PIN && is_array($settings['pin'] ?? null)
			? $settings['pin']
			: null
		;
	}

	private function buildPin(
		array $path,
		array $node,
		string $type,
		array $description,
		array $pin,
		array $taskCallbacks,
		array $documentType,
	): ActivityDecision
	{
		if (!$this->safetyPolicy->canSkip($type) && !$this->safetyPolicy->canRunTask($taskCallbacks, $documentType))
		{
			throw new ArgumentException('Unsafe pinned task');
		}

		$ports = $this->portCatalogOf($node, $description) ?? throw new ArgumentException('Ambiguous output ports');
		$port = $this->chosenPortOf($ports, $pin['portId'] ?? null);
		$outputs = $this->outputTypesOf($node, $description);
		$values = array_replace(is_array($pin['values'] ?? null) ? $pin['values'] : [], $port['values'] ?? []);

		return new ActivityDecision(
			path: $path,
			action: ActivityDecision::ACTION_PIN,
			reason: 'pinned output',
			outputValues: array_intersect_key($values, $outputs),
			outputTypes: $outputs,
			portId: $port === null ? null : $this->portNumberOf($port['id']),
		);
	}

	/**
	 * The routes a pin may leave the node by, in the order of their numbers.
	 *
	 * @return list<array{id: string, title: string}>|null null when the routes of the node are not known
	 */
	public function portsOf(array $node): ?array
	{
		$description = ($this->describeNode)((string)($node['Type'] ?? ''));
		$ports = is_array($description) ? $this->portCatalogOf($node, $description) : null;

		return $ports === null
			? null
			: array_map(static fn(array $port): array => ['id' => $port['id'], 'title' => $port['title']], $ports)
		;
	}

	/** @return list<array> the output properties of the node, each with its `Id` */
	public function outputsOf(array $node): array
	{
		$description = ($this->describeNode)((string)($node['Type'] ?? ''));

		return is_array($description) ? array_values($this->outputTypesOf($node, $description)) : [];
	}

	/**
	 * @param list<array{id: string}> $ports
	 * @throws ArgumentException when the port is unknown or a choice among several is not made
	 */
	public function chosenPortOf(array $ports, mixed $portId): ?array
	{
		if ($portId === null && count($ports) <= 1)
		{
			return $ports[0] ?? null;
		}

		foreach ($ports as $port)
		{
			if ($port['id'] === $portId)
			{
				return $port;
			}
		}

		throw new ArgumentException('Unknown output port');
	}

	/** @return list<array{id: string, title: string, values: array}>|null */
	private function portCatalogOf(array $node, array $description): ?array
	{
		$declared = [];
		foreach ((array)($description['NODE_SETTINGS']['ports'] ?? []) as $port)
		{
			if (is_array($port) && ($port['type'] ?? null) === ActivityPortType::Output->value)
			{
				$id = $port['id'] ?? null;
				$declared[] = ['id' => $id, 'title' => (string)($port['title'] ?? $id), 'values' => []];
			}
		}

		$buttons = $node['Properties']['Buttons'] ?? null;
		if ($buttons !== null)
		{
			$ports = $declared === [] ? $this->buttonPortsOf($buttons) : null;
		}
		else
		{
			$ports = $declared === [] && ($node['Children'] ?? []) !== [] ? null : $declared;
		}

		return $ports === null ? null : $this->sortedPorts($ports);
	}

	/** @return list<array{id: string, title: string, values: array}>|null */
	private function buttonPortsOf(mixed $buttons): ?array
	{
		if (!is_array($buttons))
		{
			return null;
		}

		$ports = [];
		$ids = [];
		foreach ($buttons as $raw)
		{
			$button = Button::tryFromArray($raw);
			if ($button === null || isset($ids[$button->id]))
			{
				return null;
			}

			$ids[$button->id] = true;
			$ports[] = [
				'id' => 'o' . $button->slot,
				'title' => $button->title,
				'values' => ['SelectedButtonId' => $button->id, 'SelectedButtonTitle' => $button->title],
			];
		}

		return $ports;
	}

	private function sortedPorts(array $ports): ?array
	{
		$numbered = [];
		foreach ($ports as $port)
		{
			$id = $port['id'];
			if (!is_string($id) || !preg_match(self::OUTPUT_PORT_PATTERN, $id) || isset($numbered[$id]))
			{
				return null;
			}
			$numbered[$id] = $port;
		}
		uksort($numbered, fn(string $left, string $right): int =>
			$this->portNumberOf($left) <=> $this->portNumberOf($right)
		);

		return array_values($numbered);
	}

	private function portNumberOf(string $portId): int
	{
		return (int)substr($portId, 1);
	}

	/** @return array<string, array> normalized output properties by their names */
	private function outputTypesOf(array $node, array $description): array
	{
		$outputs = is_array($description['RETURN'] ?? null) ? $description['RETURN'] : [];
		foreach ((array)($description['ADDITIONAL_RESULT'] ?? []) as $propertyKey)
		{
			$additional = $node['Properties'][$propertyKey] ?? null;
			if (is_array($additional))
			{
				$outputs = array_replace($outputs, $additional);
			}
		}

		$types = [];
		foreach ($outputs as $name => $property)
		{
			$types[$name] = FieldType::normalizeProperty(
				['Id' => (string)$name] + (is_array($property) ? $property : ['Type' => $property]),
			);
		}

		return $types;
	}

	private function refuse(string $type, array $path, string $reason, array $targets): ActivityDecision
	{
		if (!$this->safetyPolicy->canSkip($type))
		{
			throw new ArgumentException('Unsafe test settings');
		}

		return ActivityDecision::skip($path, $reason, $targets);
	}

	private function buildSubstitution(
		array $path,
		array $node,
		array $declaration,
		array $targets,
		int $ownerId,
		array $authorValues,
	): ActivityDecision
	{
		$properties = (array)($node['Properties'] ?? []);
		$overlay = [];
		foreach ($declaration['targets'] as $target)
		{
			$isOwner = ($target['source'] ?? null) === 'owner' && $ownerId > 0;
			$value = $isOwner ? ['user_' . $ownerId] : $target['emptyValue'];
			$value = array_key_exists($target['id'], $authorValues) ? $authorValues[$target['id']] : $value;
			$this->assign($overlay, $properties, $target['path'], $value);
		}
		$paths = array_column($declaration['targets'], 'path', 'id');
		foreach ($declaration['targets'] as $target)
		{
			$value = isset($target['sameAs'])
				? $this->decode($this->safetyPolicy->valueAt($properties, $target['path']))
				: null
			;
			if (is_array($value) && $value !== [])
			{
				foreach ($target['sameAs'] as $key => $targetId)
				{
					if (array_key_exists($key, $value))
					{
						$value[$key] = $this->safetyPolicy->valueAt($overlay, $paths[$targetId]);
					}
				}
				$this->assign($overlay, $properties, $target['path'], $value);
			}
		}
		foreach ($declaration['safeValues'] as $safeValue)
		{
			$this->assign($overlay, $properties, $safeValue['path'], $safeValue['value']);
		}

		return new ActivityDecision(
			path: $path,
			action: ActivityDecision::ACTION_SUBSTITUTE,
			reason: 'safe test substitution',
			targets: $targets,
			propertyOverlay: $overlay,
		);
	}

	private function assign(array &$overlay, array $properties, array $path, mixed $value): void
	{
		$root = $path[0];
		$base = array_key_exists($root, $overlay) ? $overlay[$root] : ($properties[$root] ?? null);
		$overlay[$root] = $this->withValue($base, array_slice($path, 1), $value);
	}

	private function withValue(mixed $container, array $path, mixed $value): mixed
	{
		if ($path === [])
		{
			return $value;
		}

		$container = $this->decode($container);
		$container = is_array($container) ? $container : [];
		$segment = $path[0];
		$container[$segment] = $this->withValue($container[$segment] ?? null, array_slice($path, 1), $value);

		return $container;
	}

	private function decode(mixed $value): mixed
	{
		return is_string($value) ? json_decode($value, true) : $value;
	}
}
