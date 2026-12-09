<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Suggestion\Dto;

use Bitrix\Bizproc\Internal\Service\Approval\Dto\Condition;

/**
 * A rule of one condition the own decisions of the employee suggest, with its basis: the tasks whose
 * documents match the condition and whose decision is the outcome of the candidate.
 *
 * The tasks of the other outcome the condition matches and those it has no answer for travel along, so that
 * a rule combining candidates can be checked against the history as a whole.
 */
final class Candidate
{
	public const OUTCOME_APPROVE = 'APPROVE';
	public const OUTCOME_REJECT = 'REJECT';

	/**
	 * @param string $outcome self::OUTCOME_APPROVE or self::OUTCOME_REJECT
	 * @param int[] $basis ids of the tasks the candidate rests on
	 * @param int[] $opposite ids of the tasks of the other outcome whose documents match the condition
	 * @param int[] $failed ids of the tasks whose documents the condition has no answer for
	 */
	public function __construct(
		public readonly string $field,
		public readonly string $operator,
		public readonly string $value,
		public readonly string $outcome,
		public readonly array $basis,
		public readonly array $opposite = [],
		public readonly array $failed = [],
	)
	{
	}

	public function basisCount(): int
	{
		return count($this->basis);
	}

	/**
	 * The candidate as a rule the save action of the editor accepts, without an id: it is a new rule.
	 *
	 * @param string $signedType the signed document type the rule is limited to
	 */
	public function toRule(string $signedType, int $sort): array
	{
		return [
			'sort' => $sort,
			'logic' => 'AND',
			'outcome' => $this->outcome,
			'documentType' => $signedType,
			'groups' => [
				[
					'sort' => 1,
					'logic' => 'AND',
					'conditions' => [
						[
							'kind' => Condition::KIND_FIELD,
							'field' => $this->field,
							'operator' => $this->operator,
							'value' => $this->value,
						],
					],
				],
			],
		];
	}

	public function toArray(): array
	{
		return [
			'field' => $this->field,
			'operator' => $this->operator,
			'value' => $this->value,
			'outcome' => $this->outcome,
			'basis' => $this->basis,
			'opposite' => $this->opposite,
			'failed' => $this->failed,
		];
	}

	public static function fromArray(array $candidate): self
	{
		return new self(
			field: self::asString($candidate['field'] ?? null),
			operator: self::asString($candidate['operator'] ?? null),
			value: self::asString($candidate['value'] ?? null),
			outcome: self::asString($candidate['outcome'] ?? null),
			basis: self::asIds($candidate['basis'] ?? null),
			opposite: self::asIds($candidate['opposite'] ?? null),
			failed: self::asIds($candidate['failed'] ?? null),
		);
	}

	/**
	 * @return int[]
	 */
	private static function asIds(mixed $ids): array
	{
		return is_array($ids) ? array_values(array_map('intval', array_filter($ids, 'is_numeric'))) : [];
	}

	private static function asString(mixed $value): string
	{
		return is_scalar($value) ? (string)$value : '';
	}
}
