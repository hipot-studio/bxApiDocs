<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\Analytics;

use Bitrix\Bizproc\Api\Enum\Template\CreationMethod;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeRequestSource;
use Bitrix\Bizproc\Internal\Service\Analytics\TemplateOrigin;

/**
 * The dictionary of the product analytics events of bizproc: the names, categories, sections and types the
 * events are sent with, the keys of their p parameters and the closed sets of values of those.
 *
 * A p parameter reaches the analytics as one key_value pair and main refuses a pair with a second underscore,
 * so the keys carry none and the fixed values are kebab-case. The types of activities and triggers go as their names
 * are, in CamelCase; an underscore inside any value still turns into a hyphen before sending.
 */
final class Dictionary
{
	public const TOOL = 'bizproc';

	public const EVENT_EDITOR_OPEN = 'editor_open';
	public const EVENT_TEMPLATE_CHANGE = 'template_change';
	public const EVENT_TEMPLATE_PUBLISH = 'template_publish';
	public const EVENT_WORKFLOW_START = 'workflow_start';
	public const EVENT_NODE_ERROR = 'node_error';
	public const EVENT_WORKFLOW_FINISH = 'workflow_finish';

	public const CATEGORY_EDITOR = 'editor';
	public const CATEGORY_RUNTIME = 'runtime';

	public const SECTION_NEW = 'new';
	public const SECTION_LEGACY = 'legacy';
	public const SECTION_PROCESS = 'process';
	public const SECTION_AGENT = 'agent';

	public const TYPE_CREATE = 'create';
	public const TYPE_EDIT = 'edit';
	public const TYPE_VIEW = 'view';
	public const TYPE_FIRST = 'first';
	public const TYPE_REPEAT = 'repeat';
	public const TYPE_PILOT = 'pilot';

	public const P_FROM = 'from';
	public const P_TEMPLATE = 'template';
	public const P_TRIGGER = 'trigger';
	public const P_SOURCE = 'source';
	public const P_BLOCKS = 'blocks';
	public const P_WORKFLOW = 'workflow';
	public const P_ACTIVITY = 'activity';
	public const P_ERROR = 'error';
	public const P_CREATED = 'created';
	public const P_METHOD = 'method';
	public const P_RUN = 'run';

	public const ERROR_VALIDATION = 'validation';
	public const ERROR_ACTION = 'action';
	public const ERROR_INTEGRATION = 'integration';
	public const ERROR_LIMIT = 'limit';
	public const ERROR_TIMEOUT = 'timeout';
	public const ERROR_SYSTEM = 'system';
	public const ERROR_UNKNOWN = 'unknown';

	private const START_TYPE_NONE = 'none';
	private const START_TYPE_MIXED = 'mixed';
	private const START_TYPES = [
		\CBPDocumentEventType::Manual => 'manual',
		\CBPDocumentEventType::Automation => 'automation',
		\CBPDocumentEventType::Trigger => 'trigger',
		\CBPDocumentEventType::Script => 'script',
		\CBPDocumentEventType::Create => 'create',
		\CBPDocumentEventType::Edit => 'edit',
		\CBPDocumentEventType::Delete => 'delete',
	];

	/**
	 * Returns every fixed value of the p parameters as the pair it is sent as. Ids, counts and types of
	 * activities are not fixed values and are not listed.
	 *
	 * @return list<string>
	 */
	public static function pValues(): array
	{
		$values = [];
		foreach (EntryPoint::cases() as $entryPoint)
		{
			$values[] = self::pair(self::P_FROM, $entryPoint->value);
		}

		foreach (TemplateChangeRequestSource::cases() as $source)
		{
			$values[] = self::pair(self::P_SOURCE, $source->value);
		}

		foreach (self::errorCategories() as $category)
		{
			$values[] = self::pair(self::P_ERROR, $category);
		}

		foreach ([TemplateOrigin::CREATED_NODES, TemplateOrigin::CREATED_LEGACY] as $createdIn)
		{
			$values[] = self::pair(self::P_CREATED, $createdIn);
		}

		foreach (CreationMethod::cases() as $method)
		{
			$values[] = self::pair(self::P_METHOD, $method->value);
		}

		foreach (self::runTypes() as $runType)
		{
			$values[] = self::pair(self::P_RUN, $runType);
		}

		return $values;
	}

	/**
	 * Returns the closed set of the categories of an error.
	 *
	 * @return list<string>
	 */
	public static function errorCategories(): array
	{
		return [
			self::ERROR_VALIDATION,
			self::ERROR_ACTION,
			self::ERROR_INTEGRATION,
			self::ERROR_LIMIT,
			self::ERROR_TIMEOUT,
			self::ERROR_SYSTEM,
			self::ERROR_UNKNOWN,
		];
	}

	/**
	 * Returns the type of a start event: the name of the only kind of the document event type of the start,
	 * none without a kind and mixed for a mask of several kinds or a kind the dictionary does not name.
	 *
	 * @param int $documentEventType a mask of \CBPDocumentEventType
	 * @return string
	 */
	public static function startType(int $documentEventType): string
	{
		if ($documentEventType === \CBPDocumentEventType::None)
		{
			return self::START_TYPE_NONE;
		}

		return self::START_TYPES[$documentEventType] ?? self::START_TYPE_MIXED;
	}

	/** @return list<string> The closed set of agent run types. */
	public static function runTypes(): array
	{
		return ['setup', 'restart', 'schedule', 'message', 'user', 'module'];
	}

	private static function pair(string $key, string $value): string
	{
		return $key . '_' . str_replace('_', '-', $value);
	}
}
