<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Trigger\ContextFields;

use Bitrix\Bizproc\Public\Entity\WorkflowTemplate\TemplatePublication;
use Bitrix\Bizproc\Public\Entity\WorkflowTemplate\TemplatePublicationMode;

/**
 * Contract of the node «Шаблон опубликован» over the common one of the process control nodes
 * ({@see ProcessControlTrigger}): its type, the key of its payload, its conditions and the fields it returns.
 * The node has no run, so none of the fields of a run are among its fields.
 */
final class ProcessPublishedTrigger
{
	public const TYPE = 'ProcessPublishedTrigger';

	/** The snapshot of the publication in the payload of the event: {@see TemplatePublication::toArray()}. */
	public const PAYLOAD_PUBLICATION = 'publication';

	/**
	 * The condition «Тип публикации»: the modes of {@see TemplatePublicationMode} joined by OR, and
	 * {@see self::FILTER_FIRST_ONLY} joined to them by AND.
	 */
	public const PROPERTY_PUBLICATION_TYPES = 'PublicationTypes';
	/** The condition «Кто опубликовал»: users as `user_N`, none - anybody. */
	public const PROPERTY_PUBLISHED_BY_USERS = 'PublishedByUsers';

	public const FILTER_FIRST_ONLY = 'first_only';

	/** The refusal of a publication through REST within the pause of the pair (handler, source). */
	public const REFUSAL_PUBLICATION_PAUSED = 'publication_paused';
	/** The refusal of a publication through REST once the handler has used up its limit of the window. */
	public const REFUSAL_PUBLICATION_LIMIT_REACHED = 'publication_limit_reached';
	/**
	 * The refusal of the deferred own start of a publication with the stop: the handler is gone, switched off or
	 * no longer listens by its moment. The code of the base, which checks the deferred starts of every node.
	 */
	public const REFUSAL_HANDLER_UNAVAILABLE = ProcessControlTrigger::REFUSAL_HANDLER_UNAVAILABLE;

	public const FIELD_TEMPLATE_EDITOR_URL = 'TemplateEditorUrl';
	public const FIELD_PUBLISHED_BY = 'PublishedBy';
	public const FIELD_PUBLICATION_TYPE = 'PublicationType';
	public const FIELD_IS_FIRST_PUBLICATION = 'IsFirstPublication';
	public const FIELD_TERMINATION_SCHEDULED = 'TerminationScheduled';
	public const FIELD_PUBLICATION_SOURCE = 'PublicationSource';

	/**
	 * Every value of the condition «Тип публикации».
	 *
	 * @return list<string>
	 */
	public static function getPublicationTypeFilters(): array
	{
		return [
			TemplatePublicationMode::Regular->value,
			TemplatePublicationMode::WithStop->value,
			self::FILTER_FIRST_ONLY,
		];
	}
}
