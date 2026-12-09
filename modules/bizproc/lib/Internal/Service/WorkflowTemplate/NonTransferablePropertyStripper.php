<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowTemplate;

use Bitrix\Bizproc\Internal\Service\Container;
use Bitrix\Bizproc\Public\Activity\Interface\NonTransferablePropertiesProvider;
use Bitrix\Bizproc\Runtime\ActivitySearcher\Searcher;

final class NonTransferablePropertyStripper
{
	private readonly Searcher $searcher;

	public function __construct(?Searcher $searcher = null)
	{
		$this->searcher = $searcher ?? Container::instance()->getActivitySearcherService();
	}

	/**
	 * Removes from every node of the tree the properties its activity class declares non-transferable
	 * ({@see NonTransferablePropertiesProvider}).
	 */
	public function strip(array $template): array
	{
		foreach ($template as $key => $activity)
		{
			$type = $activity['Type'] ?? null;
			$loadedCode = is_string($type) ? $this->searcher->includeActivityFile($type) : false;
			if (is_string($loadedCode))
			{
				$className = 'CBP' . $loadedCode;
				if (
					class_exists($className)
					&& isset(class_implements($className, false)[NonTransferablePropertiesProvider::class])
				)
				{
					/* @var NonTransferablePropertiesProvider $className */
					foreach ($className::getNonTransferableProperties() as $propertyName)
					{
						unset($template[$key]['Properties'][$propertyName]);
					}
				}
			}

			if (isset($activity['Children']) && is_array($activity['Children']))
			{
				$template[$key]['Children'] = $this->strip($activity['Children']);
			}
		}

		return $template;
	}
}
