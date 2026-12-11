<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\V2\Internal\Entity\Duplicate\SearchRule;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchTemplateRepository;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Saved rules, personal to their owner. A template's rule lives in the same DTO-01 shape it is
 * saved in and read back in — there is no second form of a rule in the product. A template a type
 * has drifted away from — a field gone, or a level its field no longer allows — is not repaired
 * silently: {@see getList()} marks it unapplicable and reports which of the two happened
 * ({@see FieldCatalog::checkRule()} is the single judge of both), and a prognosis by such a
 * template does not start until the user picks a different rule.
 */
final class TemplateService
{
	private const TITLE_MAX_LENGTH = 255;

	public function __construct(
		private readonly SearchTemplateRepository $repository = new SearchTemplateRepository(),
		private readonly FieldCatalog $fields = new FieldCatalog(),
	)
	{
	}

	/** @return array<int, array{id: int, title: string, rule: array, isApplicable: bool, missingFieldIds: string[], disallowedStrictnessFieldIds: string[]}> */
	public function getList(int $userId, int $entityTypeId): array
	{
		$templates = [];
		foreach ($this->repository->getListByUserAndType($userId, $entityTypeId) as $row)
		{
			try
			{
				$rule = SearchRule::fromJson((string)$row['RULE']);
			}
			catch (ArgumentException)
			{
				// An unparseable stored rule cannot be shown as a rule at all — skip it rather
				// than hand the client something it cannot render or run.
				continue;
			}

			$applicability = $this->fields->checkRule($entityTypeId, $rule, $userId);
			$templates[] = [
				'id' => (int)$row['ID'],
				'title' => (string)$row['TITLE'],
				'rule' => $rule->toArray(),
				'isApplicable' => $applicability->isApplicable(),
				'missingFieldIds' => $applicability->missingFieldIds,
				'disallowedStrictnessFieldIds' => $applicability->strictnessViolationFieldIds(),
			];
		}

		return $templates;
	}

	/** @param array $rule DTO-01, as sent by the client */
	public function save(int $userId, int $entityTypeId, string $title, array $rule): Result
	{
		$result = new Result();

		try
		{
			$searchRule = SearchRule::fromArray($rule);
		}
		catch (ArgumentException)
		{
			return $result->addError(new Error('', 'DUPLICATE_SEARCH_RULE_EMPTY'));
		}

		if ($searchRule->exceedsConditionLimit())
		{
			return $result->addError(new Error('', 'DUPLICATE_SEARCH_RULE_LIMIT_EXCEEDED'));
		}

		$title = mb_substr(trim($title), 0, self::TITLE_MAX_LENGTH);
		if ($title === '')
		{
			// No dedicated code exists for an empty title; a title-less template is, for the user, the
			// same refusal as a rule-less one — nothing meaningful was submitted to save.
			return $result->addError(new Error('', 'DUPLICATE_SEARCH_RULE_EMPTY'));
		}

		$templateId = $this->repository->add([
			'USER_ID' => $userId,
			'ENTITY_TYPE_ID' => $entityTypeId,
			'TITLE' => $title,
			'RULE' => $searchRule->toJson(),
		]);

		return $result->setData(['templateId' => $templateId]);
	}

	public function delete(int $userId, int $templateId): Result
	{
		$result = new Result();

		$template = $this->repository->getById($templateId);
		if ($template === null || (int)$template['USER_ID'] !== $userId)
		{
			// Same refusal for "does not exist" and "belongs to someone else": a template list is
			// as personal as a run, and the error must not hint at what another user saved.
			return $result->addError(new Error('', 'DUPLICATE_SEARCH_TEMPLATE_NOT_FOUND'));
		}

		$this->repository->delete($templateId);

		return $result;
	}
}
