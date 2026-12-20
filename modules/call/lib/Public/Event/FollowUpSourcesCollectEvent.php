<?php

declare(strict_types=1);

namespace Bitrix\Call\Public\Event;

use Bitrix\Call\Public\Provider\FollowUp\FollowUpSource;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;

/**
 * Collects the sources of follow-ups for call.followup.list and call.followup.get, once in a process.
 *
 * A handler answers `new EventResult(EventResult::SUCCESS, ['source' => $source])` with a {@see FollowUpSource};
 * call takes a source whose code has a range of call ids ({@see \Bitrix\Call\Service\FollowUp\FollowUpSources}).
 */
final class FollowUpSourcesCollectEvent extends Event
{
	public const MODULE_ID = 'call';
	public const TYPE = 'onFollowUpSourcesCollect';

	public function __construct()
	{
		parent::__construct(self::MODULE_ID, self::TYPE);
	}

	/**
	 * The sources of the successful answers, in the order of the handlers; any other answer is skipped.
	 *
	 * @return list<FollowUpSource>
	 */
	public function getSources(): array
	{
		$sources = [];
		foreach ($this->getResults() as $result)
		{
			$parameters = $result->getParameters();
			$source = is_array($parameters) ? ($parameters['source'] ?? null) : null;
			if ($result->getType() === EventResult::SUCCESS && $source instanceof FollowUpSource)
			{
				$sources[] = $source;
			}
		}

		return $sources;
	}
}
