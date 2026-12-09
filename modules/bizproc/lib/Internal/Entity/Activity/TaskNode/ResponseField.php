<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

use Bitrix\Main\Type\Contract\Arrayable;

/**
 * A response field of the task node (DTO-01). Type is a bizproc field type code, so the same
 * declaration feeds the executor form and the return properties. RequiredForButtons lists the
 * button ids the field is mandatory for. A field of the list type carries its options, and a field
 * whose options depend on another field carries that dependency; both are absent in a node saved
 * before they existed.
 */
final readonly class ResponseField implements Arrayable
{
	/**
	 * The options of a field travel in the parameters of every task the node creates, so their number
	 * is bounded on the server as well and not by the constructor of the form alone.
	 */
	public const MAX_OPTIONS = 50;

	public function __construct(
		public string $id,
		public string $title,
		public string $type,
		public bool $multiple = false,
		public string|array $default = '',
		public string $description = '',
		/** @var list<string> */
		public array $requiredForButtons = [],
		/** @var list<ResponseFieldOption> */
		public array $options = [],
		public ?ResponseFieldDependency $dependency = null,
	) {}

	public static function tryFromArray(mixed $raw): ?self
	{
		if (!is_array($raw))
		{
			return null;
		}

		$id = $raw['Id'] ?? null;
		$title = $raw['Title'] ?? null;
		$type = $raw['Type'] ?? null;

		if (
			!is_string($id) || $id === ''
			|| !is_string($title) || $title === ''
			|| !is_string($type) || $type === ''
		)
		{
			return null;
		}

		$default = $raw['Default'] ?? '';
		$description = $raw['Description'] ?? '';

		if ((!is_string($default) && !is_array($default)) || !is_string($description))
		{
			return null;
		}

		$requiredForButtons = [];
		foreach ((array)($raw['RequiredForButtons'] ?? []) as $buttonId)
		{
			if (!is_string($buttonId) || $buttonId === '')
			{
				return null;
			}

			$requiredForButtons[] = $buttonId;
		}

		$options = [];
		$rawOptions = $raw['Options'] ?? [];
		if (!is_array($rawOptions))
		{
			return null;
		}

		foreach ($rawOptions as $rawOption)
		{
			$option = ResponseFieldOption::tryFromArray($rawOption);
			if ($option === null)
			{
				return null;
			}

			$options[] = $option;
		}

		$dependency = null;
		if (isset($raw['DependsOn']))
		{
			$dependency = ResponseFieldDependency::tryFromArray($raw['DependsOn']);
			if ($dependency === null)
			{
				return null;
			}
		}

		return new self(
			$id,
			$title,
			$type,
			(bool)($raw['Multiple'] ?? false),
			$default,
			$description,
			$requiredForButtons,
			$options,
			$dependency,
		);
	}

	public function toArray(): array
	{
		return [
			'Id' => $this->id,
			'Title' => $this->title,
			'Type' => $this->type,
			'Multiple' => $this->multiple,
			'Default' => $this->default,
			'Description' => $this->description,
			'RequiredForButtons' => $this->requiredForButtons,
			'Options' => array_map(static fn(ResponseFieldOption $option) => $option->toArray(), $this->options),
			'DependsOn' => $this->dependency?->toArray(),
		];
	}
}
