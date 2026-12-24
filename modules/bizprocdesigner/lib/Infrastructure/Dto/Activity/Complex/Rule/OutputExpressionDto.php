<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Infrastructure\Dto\Activity\Complex\Rule;

use Bitrix\Main\Validation\Rule\NotEmpty;

class OutputExpressionDto extends BaseExpressionDto
{
	#[NotEmpty]
	public ?string $portId;
	#[NotEmpty]
	public ?string $title;
	/**
	 * C-OUTCOMES: the outcomes of the node the output is taken on - ids of the buttons of the task node and
	 * `@noExecutors`. Empty for an output that is taken whenever its rule is reached.
	 *
	 * @var list<string>
	 */
	public array $outcomes;

	/**
	 * @param list<string> $outcomes
	 */
	public function __construct(?string $portId, ?string $title, array $outcomes = [])
	{
		$this->portId = $portId;
		$this->title = $title;
		$this->outcomes = $outcomes;
	}

	public function jsonSerialize(): array
	{
		$result = [
			'portId' => $this->portId,
			'title' => $this->title,
		];

		// written only when set: an output of any other node keeps the shape it always had
		if ($this->outcomes !== [])
		{
			$result['outcomes'] = $this->outcomes;
		}

		return $result;
	}

	public static function fromArray(array $data): self
	{
		$outcomes = [];
		foreach ((array)($data['outcomes'] ?? []) as $outcome)
		{
			if (is_string($outcome) && $outcome !== '')
			{
				$outcomes[] = $outcome;
			}
		}

		return new self(
			$data['portId'] ?? null,
			$data['title'] ?? null,
			array_values(array_unique($outcomes)),
		);
	}
}
