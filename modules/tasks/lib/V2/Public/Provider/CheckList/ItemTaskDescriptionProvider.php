<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Provider\CheckList;

use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink\TaskLinkService;
use Bitrix\Tasks\V2\Public\Provider\Params\CheckList\ItemTaskDescriptionParams;

/**
 * The description a task born from a checklist item would carry, the quote of the origin inside it.
 *
 * The form of creation opens on it and nothing is written yet, so a refusal is answered with nothing: an item that
 * cannot give birth to a task has no description to show, and the caller opens the form on the description the
 * creation composes itself. Whether the asking user may see it at all is decided by the link service, the owner of
 * the operation this description precedes.
 */
class ItemTaskDescriptionProvider
{
	public function __construct(private readonly TaskLinkService $taskLinkService)
	{

	}

	public function get(ItemTaskDescriptionParams $params): ?string
	{
		$result = $this->taskLinkService->buildTaskDraft($params->itemId, $params->userId);
		if (!$result->isSuccess())
		{
			return null;
		}

		$draft = $result->getObject();

		return $draft instanceof Entity\Task ? $draft->description : null;
	}
}
