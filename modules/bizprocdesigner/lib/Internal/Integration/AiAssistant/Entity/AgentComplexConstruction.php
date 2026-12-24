<?php

namespace Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Entity;

use Bitrix\Main\Type\Contract\Arrayable;

/**
 * A single construction inside a complex-node rule (DTO-01), symmetric to the domain
 * {@see \Bitrix\BizprocDesigner\Infrastructure\Dto\Activity\Complex\Rule\ConstructionDto}.
 *
 * The kind is one of {@see self::TYPES}; conditions collapse the domain
 * `condition:if`/`condition:and`/`condition:or` into a single `condition` whose joiner lives in the
 * expression (DTO-03). A `loop` carries its exit condition rows in that same condition shape.
 * `code`/`php` are not expressible in the allowlist by construction. The type-specific payload is kept as a normalized array - the same shape the agent sent - which the
 * forward converter maps to the domain expression DTOs.
 */
final class AgentComplexConstruction implements Arrayable
{
	public const TYPE_CONDITION = 'condition';
	public const TYPE_ACTION = 'action';
	public const TYPE_FILTER = 'filter';
	public const TYPE_OUTPUT = 'output';
	public const TYPE_LOOP = 'loop';
	public const TYPE_BASE_SETTINGS = 'base-settings';

	/** @var list<string> closed allowlist of construction kinds */
	public const TYPES = [
		self::TYPE_CONDITION,
		self::TYPE_ACTION,
		self::TYPE_FILTER,
		self::TYPE_OUTPUT,
		self::TYPE_LOOP,
		self::TYPE_BASE_SETTINGS,
	];

	/**
	 * @param string $type one of {@see self::TYPES}
	 * @param array $expression type-specific payload: condition (DTO-03) / action / filter / output / loop
	 */
	public function __construct(
		public readonly string $type,
		public readonly array $expression,
	) {}

	/**
	 * Output port id (oN) declared by an `output` construction; `null` for any other kind.
	 * Used to project the complex node's dynamic output ports from its own rules.
	 */
	public function getOutputPortId(): ?string
	{
		if ($this->type !== self::TYPE_OUTPUT)
		{
			return null;
		}

		$portId = $this->expression['portId'] ?? null;

		return is_string($portId) && $portId !== '' ? $portId : null;
	}

	/**
	 * Auxiliary (tool) port id (aN) an `action` construction binds via `auxPortId`; `null` for any other kind
	 * or an action without one. Like an `output` port it is a source endpoint of a connection, so it is part of
	 * the complex node's dynamic output-port projection used to validate links leaving the node.
	 */
	public function getAuxPortId(): ?string
	{
		if (!$this->carriesSubAction())
		{
			return null;
		}

		$portId = $this->expression['auxPortId'] ?? null;

		return is_string($portId) && $portId !== '' ? $portId : null;
	}

	/**
	 * Name of the loop activity a `loop` construction carries - the object `{=<name>:Iteration}` addresses;
	 * `null` for any other kind or a new loop the server has not named yet.
	 */
	public function getLoopName(): ?string
	{
		if ($this->type !== self::TYPE_LOOP)
		{
			return null;
		}

		$name = $this->expression['name'] ?? null;

		return is_string($name) && $name !== '' ? $name : null;
	}

	public function carriesSubAction(): bool
	{
		return $this->type === self::TYPE_ACTION || $this->type === self::TYPE_BASE_SETTINGS;
	}

	public function carriesSettings(): bool
	{
		return $this->carriesSubAction() || $this->type === self::TYPE_FILTER;
	}

	public function toArray(): array
	{
		return [
			'type' => $this->type,
			$this->type => $this->expression,
		];
	}
}
