<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Analytics;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Internal\Service\Template\FirstPublicationWriter;
use Bitrix\Bizproc\Internal\Service\Template\PublicationKind;
use Bitrix\Bizproc\Internal\Service\TemplateChange\TemplateChangeDiffBuilder;
use Bitrix\Bizproc\Public\Service\Analytics\Dictionary;
use Bitrix\Bizproc\Workflow\Template\Converter\NodesToTemplate;

/**
 * What a write of a template tells the analytics of publications. The facts are taken before the write - after it
 * the row already carries the publication being made - and are reported by the owner of the transaction of the
 * write once that transaction is committed.
 *
 * Of the old editor only the creation of a process is a publication. Robots, a stub without a common version and
 * a write without a graph publish nothing.
 */
final class TemplatePublicationFacts
{
	private const FRAME_TYPE = 'EmptyBlockActivity';

	private readonly PublicationKind $kind;
	private readonly bool $isNodes;
	private readonly int $blocks;

	private function __construct(PublicationKind $kind, array $template)
	{
		$this->kind = \CBPHelper::isEmptyValue($template) ? PublicationKind::None : $kind;
		$this->isNodes = self::isNodesGraph($template);
		$this->blocks = $this->isNodes ? self::countNodesBlocks($template) : self::countRootChildren($template);
	}

	/**
	 * Facts of a template being created. A graph created with its common version is published even when the
	 * start list never shows it: that cut-off concerns the date of the first publication, not the fact.
	 *
	 * @param array $fields the fields the template is created with
	 * @param bool $withoutCommonVersion the creation of a stub nobody can start yet
	 * @return self
	 */
	public static function forInsert(array $fields, bool $withoutCommonVersion): self
	{
		$template = self::templateOf($fields);
		$isPublication = !$withoutCommonVersion && (self::isNodesGraph($template) || self::isLegacyProcess($fields));

		return new self($isPublication ? PublicationKind::First : PublicationKind::None, $template);
	}

	/**
	 * Facts of a write of the common version of an existing template, asked before the write.
	 *
	 * @param int $templateId
	 * @param array $fields the fields the template is rewritten with
	 * @return self
	 */
	public static function forUpdate(int $templateId, array $fields): self
	{
		$template = self::templateOf($fields);
		if (!self::isNodesGraph($template))
		{
			return new self(PublicationKind::None, $template);
		}

		return new self((new FirstPublicationWriter())->kindForUpdate($templateId, $fields, true), $template);
	}

	/**
	 * Whether a write of the common version may be a publication the analytics speaks about: it carries a
	 * non-empty graph of the new editor. Nothing is read, so the writer asks it before it decides to lock the row
	 * and to take the facts.
	 *
	 * @param array $fields the fields the template is rewritten with
	 * @return bool
	 */
	public static function isPublicationCandidate(array $fields): bool
	{
		return self::isNodesGraph(self::templateOf($fields));
	}

	/**
	 * Facts of a publication of a snapshot to a pilot audience.
	 *
	 * @param array $executableFields the snapshot being published
	 * @return self
	 */
	public static function forPilot(array $executableFields): self
	{
		$template = self::templateOf($executableFields);

		return new self(self::isNodesGraph($template) ? PublicationKind::Pilot : PublicationKind::None, $template);
	}

	/**
	 * Whether the write is a publication the analytics speaks about: one of a non-empty graph.
	 *
	 * @return bool
	 */
	public function isReportable(): bool
	{
		return $this->kind !== PublicationKind::None;
	}

	/**
	 * Returns the editor the published graph belongs to: new or legacy.
	 *
	 * @return string
	 */
	public function section(): string
	{
		return $this->isNodes ? Dictionary::SECTION_NEW : Dictionary::SECTION_LEGACY;
	}

	/**
	 * Returns what the write publishes.
	 *
	 * @return PublicationKind
	 */
	public function kind(): PublicationKind
	{
		return $this->kind;
	}

	/**
	 * Returns the number of blocks of the published graph: the nodes of the canvas, triggers included and frames
	 * left out, or the children of the root activity of a legacy graph.
	 *
	 * @return int
	 */
	public function blocks(): int
	{
		return $this->blocks;
	}

	private static function templateOf(array $fields): array
	{
		return is_array($fields['TEMPLATE'] ?? null) ? $fields['TEMPLATE'] : [];
	}

	private static function isNodesGraph(array $template): bool
	{
		return ($template[0][NodesToTemplate::ELEMENT_TYPE] ?? '') === NodesToTemplate::ROOT_NODE_TYPE;
	}

	/**
	 * The type the loader writes the row with, so a robot or an automation template is told apart the same way.
	 */
	private static function isLegacyProcess(array $fields): bool
	{
		$type = \CBPWorkflowTemplateLoader::getLoader()->getTemplateType($fields);

		return $type === WorkflowTemplateType::Default->value;
	}

	private static function countNodesBlocks(array $template): int
	{
		$blocks = array_filter(
			TemplateChangeDiffBuilder::indexBlocksById($template),
			static fn(array $block): bool => ($block[NodesToTemplate::ELEMENT_TYPE] ?? null) !== self::FRAME_TYPE,
		);

		return count($blocks);
	}

	private static function countRootChildren(array $template): int
	{
		$children = $template[0][NodesToTemplate::ELEMENT_CHILDREN] ?? null;

		return is_array($children) ? count($children) : 0;
	}
}
