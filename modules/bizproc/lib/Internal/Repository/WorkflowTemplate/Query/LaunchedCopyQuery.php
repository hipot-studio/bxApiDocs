<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\Query;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateSection;
use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateSectionTable;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateSettingsTable;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;

/**
 * The only place that knows how a system AI-agent template is linked to its launched copies and
 * what counts as an active copy. Shared by the grid filter by system template and by the
 * exists-check behind the existing-runs warning, so the warning and the list it opens can never
 * disagree on the set of agents.
 *
 * Operates on a query built over WorkflowTemplateTable and knows nothing about the grid or about
 * the user's filter state: it takes a query and a list of system codes, nothing else.
 */
final class LaunchedCopyQuery
{
	private const ORIGIN_SETTING = 'ORIGIN_SETTING';

	/**
	 * Registers the origin-setting join on $query and returns the "launched copy of one of these
	 * system templates" predicate. The predicate is returned rather than applied because its two
	 * consumers combine it differently: the exists-check applies it as is, the grid filter ORs it
	 * with its own SYSTEM_CODE branch.
	 *
	 * The NAME predicate stays in the join ON clause: in the top-level WHERE it would make the
	 * LEFT JOIN null-rejecting and cut off system rows, which carry no origin setting at all.
	 *
	 * @param list<string> $systemCodes
	 */
	public static function joinOriginLink(Query $query, array $systemCodes): ConditionTree
	{
		$query->registerRuntimeField(
			self::ORIGIN_SETTING,
			new Reference(
				self::ORIGIN_SETTING,
				WorkflowTemplateSettingsTable::class,
				Join::on('this.ID', 'ref.TEMPLATE_ID')
					->where('ref.NAME', WorkflowTemplateSettingsTable::ORIGIN_SYSTEM_CODE),
			),
		);

		return Query::filter()->whereIn(self::ORIGIN_SETTING . '.VALUE', $systemCodes);
	}

	/**
	 * Narrows the query to active launched copies: a copy (SYSTEM_CODE IS NULL) that has been
	 * started (ACTIVATED_AT IS NOT NULL) and is switched on (ACTIVE = 'Y').
	 *
	 * ACTIVE is not a live-run check: the flag is written when the template is copied and is
	 * cleared only while the launch of the copy waits for its wizard, when the copy is hidden
	 * anyway ({@see self::excludePendingLaunch()}). It separates copies from system rows, which are
	 * installed inactive, and keeps this definition symmetric with the grid filter.
	 */
	public static function applyActive(Query $query): void
	{
		$query->where(self::buildActiveCondition());
	}

	/**
	 * Narrows the query to everything that is not an active launched copy: system rows, copies
	 * that were never started and copies that are switched off. Exact negation of applyActive(),
	 * so both branches of an activity filter always partition the same set.
	 */
	public static function applyInactive(Query $query): void
	{
		$query->where(self::buildActiveCondition()->negative());
	}

	/**
	 * Drops the copies whose launch is not confirmed yet ({@see WorkflowTemplateSettingsTable::AI_AGENT_LAUNCH_PENDING}):
	 * until the setup wizard confirms it such a copy exists for nobody but the cleanup. An anti-semi-join, so
	 * that the rows of the query are neither multiplied nor cut off: system rows carry no marker and stay.
	 */
	public static function excludePendingLaunch(Query $query): void
	{
		$query->whereNotIn(
			'ID',
			WorkflowTemplateSettingsTable::query()
				->setSelect(['TEMPLATE_ID'])
				->where('NAME', WorkflowTemplateSettingsTable::AI_AGENT_LAUNCH_PENDING),
		);
	}

	/**
	 * Narrows the query to copies of an AI agent: a Nodes template of the AI_AGENT section with no system code
	 * that somebody has launched (ACTIVATED_AT and ACTIVATED_BY are set). A source the user built himself lives
	 * in the same section as a Nodes template without a system code, but carries no activation and stays out.
	 * The only definition of a copy: the deletion of an abandoned launch, the abandonment and the cleanup all
	 * use it. The section is a semi-join, so the rows of the query are never multiplied.
	 */
	public static function applyAiAgentCopy(Query $query): void
	{
		$query
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->whereNull('SYSTEM_CODE')
			->whereNotNull('ACTIVATED_AT')
			->whereNotNull('ACTIVATED_BY')
		;
		self::applyAiAgentSection($query);
	}

	/**
	 * Narrows the query to the templates of the AI_AGENT section. A semi-join, so the rows of the query
	 * are never multiplied.
	 *
	 * Asked apart from {@see self::applyAiAgentCopy()} by the predicates that already carry their own
	 * definition of a live copy and only lack the section: a Nodes template without a system code is no
	 * agent by itself, and the feature of access must not reach one.
	 */
	public static function applyAiAgentSection(Query $query): void
	{
		$query->whereIn(
			'ID',
			WorkflowTemplateSectionTable::query()
				->setSelect(['TEMPLATE_ID'])
				->where('SECTION_ID', WorkflowTemplateSection::AiAgent->value),
		);
	}

	public static function applyAiAgentOriginal(Query $query, array $hiddenSystemCodes): void
	{
		$query
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->whereNull('ACTIVATED_AT')
		;
		self::applyAiAgentSection($query);
		self::excludePendingLaunch($query);

		if ($hiddenSystemCodes)
		{
			$query->where(
				Query::filter()
					->logic('or')
					->whereNull('SYSTEM_CODE')
					->whereNotIn('SYSTEM_CODE', $hiddenSystemCodes),
			);
		}
	}

	public static function isAiAgentCopy(int $templateId): bool
	{
		if ($templateId <= 0)
		{
			return false;
		}

		$query = WorkflowTemplateTable::query()
			->setSelect(['ID'])
			->where('ID', $templateId)
			->setLimit(1)
		;
		self::applyAiAgentCopy($query);

		return !empty($query->fetch());
	}

	private static function buildActiveCondition(): ConditionTree
	{
		return Query::filter()
			->whereNull('SYSTEM_CODE')
			->whereNotNull('ACTIVATED_AT')
			->where('ACTIVE', 'Y')
		;
	}
}
