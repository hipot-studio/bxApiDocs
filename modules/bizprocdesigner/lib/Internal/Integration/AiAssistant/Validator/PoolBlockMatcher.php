<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Validator;

use Bitrix\Bizproc\Workflow\Template\Converter\NodesToTemplate;
use Bitrix\BizprocDesigner\Internal\Entity\NodeType;
use Bitrix\BizprocDesigner\Internal\Integration\AiAssistant\Service\AiAssistantWorkflowTemplateConverterService;

/**
 * Single source of the pool identity predicate for the agent graph model.
 *
 * The external agent reads a pool as a block of the activity class PoolNode, advertised lowercased like the
 * rest of the catalog, so the type is matched case-insensitively the way {@see FrameBlockMatcher} matches a frame.
 * The saved template, on the contrary, is recognised by the exact class {@see self::POOL_CLASS} and the node type
 * {@see NodeType::Pool} ({@see self::isSavedPool()}).
 */
final class PoolBlockMatcher
{
	public const POOL_CLASS = 'PoolNode';

	public static function matches(mixed $type): bool
	{
		return is_string($type) && mb_strtolower($type) === mb_strtolower(self::POOL_CLASS);
	}

	/**
	 * Whether a saved child of a template is a pool: the exact class {@see self::POOL_CLASS} saved with the node type
	 * {@see NodeType::Pool}. The read shows the lanes of such a child and the write restores it from its snapshot.
	 * A child of the class saved with any other node - a pool an earlier write built as an ordinary block - is
	 * neither: it is read without lanes and written the way it was saved.
	 */
	public static function isSavedPool(array $child): bool
	{
		$node = $child[AiAssistantWorkflowTemplateConverterService::NODE_ELEMENT] ?? null;

		return ($child[NodesToTemplate::ELEMENT_TYPE] ?? null) === self::POOL_CLASS
			&& is_array($node)
			&& ($node['type'] ?? null) === NodeType::Pool->value;
	}
}
