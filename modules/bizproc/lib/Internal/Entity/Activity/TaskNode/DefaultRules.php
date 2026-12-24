<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

/**
 * C-DEFAULT-RULES: the value of the property `Rules` a new task node starts with, in the shape the rules
 * panel saves. The answer «Утвердить» leaves by E1 and «Отклонить» by E2: one card with one «Выход» each,
 * its `outcomes` naming the button (C-OUTCOMES). The cards live in the container of the input port G1,
 * where the panel shows the rules of a node with an input and keeps the rules of the author.
 */
final class DefaultRules
{
	/** The input port G1 the node is described with, the key of the container of its rules. */
	public const INPUT_PORT_ID = 'i0';

	private const EXITS = [
		DefaultButtons::APPROVE_ID => ['portId' => 'o0', 'title' => 'E1'],
		DefaultButtons::REJECT_ID => ['portId' => 'o1', 'title' => 'E2'],
	];

	/**
	 * @return array<string, array{portId: string, ruleCards: list<array>}>
	 */
	public static function toArray(): array
	{
		$ruleCards = [];
		foreach (self::EXITS as $buttonId => $exit)
		{
			$cardId = 'task-node-default-' . $buttonId;
			$ruleCards[] = [
				'id' => $cardId,
				'constructions' => [
					[
						'id' => $cardId . '-output',
						'type' => 'output',
						'expression' => [
							'portId' => $exit['portId'],
							'title' => $exit['title'],
							'outcomes' => [$buttonId],
						],
					],
				],
			];
		}

		$key = self::INPUT_PORT_ID;

		return [
			$key => [
				'portId' => $key,
				'ruleCards' => $ruleCards,
			],
		];
	}
}
